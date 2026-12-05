"""Pack the Tanod rice extent GeoPackage's native WGS84 grid into SQLite."""
import math
import sqlite3
import sys
import zlib

import numpy as np
from osgeo import gdal, ogr, osr

SIZE = 256
STEP = 0.0004491576420597607

gdal.UseExceptions()
ogr.UseExceptions()
source = ogr.Open(sys.argv[1])
layer = source.GetLayerByName("rice_extent")
xmin, xmax, ymin, ymax = layer.GetExtent()
srs = osr.SpatialReference()
srs.ImportFromEPSG(4326)
if layer.GetSpatialRef().GetAuthorityCode(None) != "4326":
    raise ValueError("The mask must use EPSG:4326")

# Derive the raster grid from the GeoPackage origin. The polygons are the
# dissolved outlines of 5x5 source pixel groups, with all vertices on this grid.
width = round((xmax - xmin) / STEP)
height = round((ymax - ymin) / STEP)
for extent, count in [(xmax - xmin, width), (ymax - ymin, height)]:
    if abs(extent - count * STEP) > 1e-8:
        raise ValueError("Unexpected rice extent grid alignment")

expected_cells = 0.0
for feature in layer:
    geometry = feature.GetGeometryRef()
    expected_cells += geometry.GetArea() / STEP**2
    for polygon in geometry:
        for ring in polygon:
            vertices = np.asarray(ring.GetPoints())[:, :2]
            vertices = (vertices - (xmin, ymin)) / STEP
            if np.max(np.abs(vertices - np.rint(vertices))) > 1e-6:
                raise ValueError("Polygon contains a vertex outside the rice grid")
layer.ResetReading()

count = 0
with sqlite3.connect(sys.argv[2]) as output:
    output.executescript("""
        CREATE TABLE grid (west REAL, south REAL, step REAL, width INTEGER, height INTEGER);
        CREATE TABLE tile (x INTEGER, y INTEGER, bitmap BLOB, PRIMARY KEY (x, y)) WITHOUT ROWID;
    """)
    output.execute("INSERT INTO grid VALUES (?, ?, ?, ?, ?)", (xmin, ymin, STEP, width, height))
    for row in range(math.ceil(height / SIZE)):
        bottom = ymin + row * SIZE * STEP
        for col in range(math.ceil(width / SIZE)):
            left = xmin + col * SIZE * STEP
            layer.SetSpatialFilterRect(left, bottom, left + SIZE * STEP, bottom + SIZE * STEP)
            if not layer.GetFeatureCount():
                continue
            raster = gdal.GetDriverByName("MEM").Create("", SIZE, SIZE, 1, gdal.GDT_Byte)
            raster.SetGeoTransform((left, STEP, 0, bottom + SIZE * STEP, 0, -STEP))
            raster.SetProjection(srs.ExportToWkt())
            gdal.RasterizeLayer(raster, [1], layer, burn_values=[1])
            bits = raster.ReadAsArray()[::-1]
            occupied = int(bits.sum())
            if occupied:
                count += occupied
                bitmap = np.packbits(bits, bitorder="little").tobytes()
                output.execute("INSERT INTO tile VALUES (?, ?, ?)", (col, row, zlib.compress(bitmap)))

    if abs(count - expected_cells) > 0.01:
        raise ValueError(f"Expected {expected_cells:.3f} rice cells, rasterized {count}")
    print(f"Verified {count:,} original rice cells on the native WGS84 grid.")
