# @author Florent HAZARD <f.hazard@sowapps.com>
"""Characters absent from the main font are drawn, and the frame limits still hold."""
from pathlib import Path
import runpy
from PIL import Image
import io

snap = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/snapshot.py'))


def cell(char, wide=1):
    image = Image.open(io.BytesIO(snap['paint'](f'8\n{char}'.encode())))
    return image.crop((10, 10, 10+10*wide, 30))


missing = cell('\U0010fffd')
box = snap['drawn']
from PIL import ImageFont
main = ImageFont.truetype('/usr/share/fonts/truetype/dejavu/DejaVuSansMono.ttf', 16)
assert box(main, 'A') and not box(main, '\u23bf')
for char in '\u23bf\u23f5\u273b\u2733':
    assert len(set(cell(char).tobytes())) > 1, hex(ord(char))
blue = cell('\U0001f535', 2)
assert any(blue.getpixel((x, y))[2] > 150 and blue.getpixel((x, y))[0] < 90 for x in range(20) for y in range(20)), 'Colored dot'
for bad in (b'0\nx', b'500\nx', b'10\n'+b'x\n'*151):
    try:
        snap['paint'](bad)
    except ValueError:
        continue
    raise AssertionError('Unbounded frame')
print('Missing characters, colored dots and frame limits passed.')
