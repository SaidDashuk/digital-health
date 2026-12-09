"""Generate the project icon as PNG with no third-party dependencies."""
from math import hypot
from pathlib import Path
import struct
import zlib

ROOT = Path(__file__).resolve().parents[1]
POINTS = [(0.23, 0.52), (0.39, 0.52), (0.46, 0.36), (0.54, 0.65), (0.60, 0.46), (0.77, 0.46)]


def distance(x, y, p, q):
    dx, dy = q[0] - p[0], q[1] - p[1]
    t = min(1, max(0, ((x - p[0]) * dx + (y - p[1]) * dy) / (dx * dx + dy * dy)))
    return hypot(x - p[0] - t * dx, y - p[1] - t * dy)


def chunk(kind, data):
    return struct.pack(">I", len(data)) + kind + data + struct.pack(">I", zlib.crc32(kind + data))


sizes = {
    192: ROOT / "public/assets/icon-192.png",
    512: ROOT / "public/assets/icon-512.png",
    1024: ROOT / "clients/ios/App/Assets.xcassets/AppIcon.appiconset/app-icon.png",
}
for size, destination in sizes.items():
    if not destination.parent.is_dir():
        continue
    rows = []
    for row in range(size):
        pixels = bytearray([0])
        y = (row + 0.5) / size
        for col in range(size):
            x = (col + 0.5) / size
            radius = hypot(x - 0.43, y - 0.40)
            shine = max(0, 1 - radius * 1.2)
            background = (int(8 + 15 * shine), int(67 + 45 * shine), int(55 + 31 * shine))
            d = min(distance(x, y, p, q) for p, q in zip(POINTS, POINTS[1:]))
            blend = max(0, min(1, (0.026 - d) * size + 0.5))
            pixels.extend(round(base * (1 - blend) + lit * blend) for base, lit in zip(background, (225, 255, 241)))
        rows.append(bytes(pixels))
    header = struct.pack(">IIBBBBB", size, size, 8, 2, 0, 0, 0)
    destination.write_bytes(
        b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", header) + chunk(b"IDAT", zlib.compress(b"".join(rows))) + chunk(b"IEND", b"")
    )
