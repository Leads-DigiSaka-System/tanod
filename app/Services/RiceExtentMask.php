<?php

namespace App\Services;

use PDO;
use PDOStatement;
use RuntimeException;

final class RiceExtentMask
{
    private const TILE_SIZE = 256;

    private const TILE_BYTES = self::TILE_SIZE * (self::TILE_SIZE >> 3);

    private PDOStatement $lookup;

    /** @var array{west: float, south: float, step: float, width: int, height: int} */
    private array $grid;

    /** @var array<string, string|null> */
    private array $tiles = [];

    public readonly string $fingerprint;

    public function __construct(string $filename)
    {
        if (! is_readable($filename)) {
            throw new RuntimeException('The configured rice extent mask is unavailable.');
        }

        $this->fingerprint = hash_file('sha256', $filename);
        $database = new PDO('sqlite:'.$filename, options: [
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
        ]);
        $this->grid = $database->query('SELECT west, south, step, width, height FROM grid')->fetch(PDO::FETCH_ASSOC);
        $this->lookup = $database->prepare('SELECT bitmap FROM tile WHERE x = ? AND y = ?');
    }

    public function cellAt(float $longitude, float $latitude): ?string
    {
        $x = (int) floor(($longitude - $this->grid['west']) / $this->grid['step']);
        $y = (int) floor(($latitude - $this->grid['south']) / $this->grid['step']);
        if ($x < 0 || $x >= $this->grid['width'] || $y < 0 || $y >= $this->grid['height']) {
            return null;
        }

        $tile = $this->tile(intdiv($x, self::TILE_SIZE), intdiv($y, self::TILE_SIZE));
        $bit = ($y % self::TILE_SIZE) * self::TILE_SIZE + $x % self::TILE_SIZE;
        if ($tile === null || (ord($tile[intdiv($bit, 8)]) & (1 << ($bit % 8))) === 0) {
            return null;
        }

        return $x.':'.$y;
    }

    /** @return array{south: float, north: float, west: float, east: float} */
    public function bounds(string $cell): array
    {
        [$x, $y] = array_map('intval', explode(':', $cell));
        $step = $this->grid['step'];
        $south = $this->grid['south'] + $y * $step;
        $west = $this->grid['west'] + $x * $step;

        return ['south' => $south, 'north' => $south + $step, 'west' => $west, 'east' => $west + $step];
    }

    private function tile(int $x, int $y): ?string
    {
        $key = $x.':'.$y;
        if (! array_key_exists($key, $this->tiles)) {
            $this->lookup->execute([$x, $y]);
            $compressed = $this->lookup->fetchColumn();
            $this->lookup->closeCursor();

            $bitmap = $compressed === false ? null : gzuncompress($compressed, self::TILE_BYTES);
            if ($bitmap !== null && ($bitmap === false || strlen($bitmap) !== self::TILE_BYTES)) {
                throw new RuntimeException('The rice extent mask contains a damaged tile.');
            }

            $this->tiles[$key] = $bitmap;
        }

        return $this->tiles[$key];
    }
}
