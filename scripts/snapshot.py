#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Render one bounded tmux grid. No files, terminal commands or external resources."""
import io
import re
import sys
import unicodedata
from PIL import Image, ImageDraw, ImageFont

BASE = ('#17191f','#ec7774','#a0d791','#f0c77b','#7cb5ed','#cf9ae8','#7bd8dc','#dce1ea',
        '#828994','#ff9696','#c2efa8','#ffe09c','#b2d8ff','#f2bdff','#91f1f1','#ffffff')
SGR = re.compile(r'\x1b\[([0-9;:]*)m')


def indexed(n):
    if n < 16:
        return BASE[n]
    if n >= 232:
        return (8 + 10*(n-232),)*3
    shades = (0,95,135,175,215,255)
    return tuple(shades[(n-16)//v % 6] for v in (36,6,1))


def style(params, current):
    parts = iter(params.replace('::',':').replace(':',';').split(';'))
    fg,bg,bold,reverse = current
    for part in parts:
        code = int(part or 0)
        if code == 0:
            fg,bg,bold,reverse = 7,0,False,False
        elif code in (1,22):
            bold = code == 1
        elif code in (7,27):
            reverse = code == 7
        elif code == 39:
            fg = 7
        elif code == 49:
            bg = 0
        elif 30 <= code <= 37 or 90 <= code <= 97:
            fg = code-30 if code < 90 else code-82
        elif 40 <= code <= 47 or 100 <= code <= 107:
            bg = code-40 if code < 100 else code-92
        elif code in (38,48):
            fmt = next(parts)
            color = int(next(parts)) if fmt == '5' else tuple(int(next(parts)) for _ in range(3))
            if code == 38:
                fg = color
            else:
                bg = color
    return fg,bg,bold,reverse


def paint(data):
    cols, frame = data.decode('utf-8').split('\n',1)
    cols = int(cols)
    rows = frame.removesuffix('\n').split('\n')
    if not (1 <= cols <= 400 and 1 <= len(rows) <= 150):
        raise ValueError()
    fonts = [ImageFont.truetype('/usr/share/fonts/truetype/dejavu/DejaVuSansMono'+suffix+'.ttf',16)
             for suffix in ('','-Bold')]
    image = Image.new('RGB',(20+cols*10,20+len(rows)*20),BASE[0])
    draw = ImageDraw.Draw(image)
    state = (7,0,False,False)
    for row,line in enumerate(rows):
        x,y = 10,10+row*20
        parts = SGR.split(line)
        for i,part in enumerate(parts):
            if i % 2:
                state = style(part,state)
                continue
            fg,bg,bold,reverse = state
            if reverse:
                fg,bg = bg,fg
            def color(value):
                return indexed(value) if isinstance(value,int) else value
            text = unicodedata.normalize('NFC',part)
            for char in text:
                if x >= 10+cols*10:
                    break
                if unicodedata.category(char).startswith('C') or unicodedata.combining(char):
                    continue
                width = 20 if unicodedata.east_asian_width(char) in ('W','F') else 10
                if bg != 0:
                    draw.rectangle((x,y,x+width-1,y+19),fill=color(bg))
                if char != ' ':
                    draw.text((x,y),char,font=fonts[int(bold)],fill=color(fg))
                x += width
    buffer=io.BytesIO()
    image.save(buffer,format='PNG',compress_level=3)
    return buffer.getvalue()


if __name__ == '__main__':
    try:
        if sys.argv[1:] == ['--check']:
            paint(b'8\nReady')
        elif not sys.argv[1:]:
            data = sys.stdin.buffer.read(65545)
            if len(data)>65544:
                raise ValueError()
            sys.stdout.buffer.write(paint(data))
        else:
            raise ValueError()
    except Exception:
        sys.exit(1)
