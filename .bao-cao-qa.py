from collections import Counter
from pathlib import Path
import re

from docx import Document
from docx.oxml.ns import qn
from PIL import Image, ImageDraw, ImageOps
import pdfplumber

doc = Document('OUTPUT/Bao_cao_DATN_da_chinh.docx')
source = Document('C:/Users/84335/Downloads/Bao_cao_DATN.docx')
assert len(doc.tables) == len(source.tables) == 29
assert len(doc.inline_shapes) == len(source.inline_shapes)
assert len(doc.sections) == len(source.sections)
for a,b in zip(doc.sections, source.sections):
    for margin in ('left_margin','right_margin','top_margin','bottom_margin'):
        assert getattr(a,margin)==getattr(b,margin)
assert not any('TÀI LIỆU THAM KHẢO' in p.text.upper() for p in doc.paragraphs)
assert not re.search(r'\[[1-8]\]', '\n'.join(doc._element.xpath('.//w:t/text()')))
assert len([s for s in doc._element.xpath('.//w:instrText/text()') if s.strip().startswith('TOC')]) == 3

def size(style):
    return style.font.size.pt if style.font.size else size(style.base_style)

for style,expected in [('Normal',13),('Heading 1',14),('Heading 2',13),('Heading 3',13),
                       ('Report Table',13),('Caption',13),('table of figures',13)]:
    assert size(doc.styles[style]) == expected, style

for table in doc.tables[1:]:
    borders = table._tbl.tblPr.find(qn('w:tblBorders'))
    for side in ('top','left','bottom','right','insideH','insideV'):
        node = borders.find(qn('w:'+side))
        assert node.get(qn('w:color')) == '000000' and node.get(qn('w:val')) == 'single'

def normalize(text):
    return ' '.join(text.replace('\u200b','').split())

work = Path('.codex-artifacts/bao-cao-thay-final')
images = sorted(work.glob('page-*.png'))
with pdfplumber.open('OUTPUT/Bao_cao_DATN_da_chinh.pdf') as pdf:
    assert len(images) == len(pdf.pages)
    printed = {}
    reported = Counter()
    target_pages = []
    for number,p in enumerate(pdf.pages,1):
        lines = (p.extract_text() or '').splitlines()
        assert lines or p.images, f'Empty page {number}'
        if len(lines)==1 and lines[0].isdigit() and not p.images:
            print('Blank page:',number)
        assert not any('Error! Reference' in x or 'TÀI LIỆU THAM KHẢO' in x for x in lines)
        if lines and lines[-1].isdigit():
            printed[int(lines[-1])] = normalize(' '.join(lines[:-1]))
        if any('Kiểu dữ liệu' in line and 'Ràng buộc' in line for line in lines):
            target_pages.append(number)
    for p in doc.paragraphs:
        if p.style.name not in ('toc 1','toc 2','toc 3','table of figures') or '\t' not in p.text:
            continue
        label,end = p.text.rsplit('\t',1)
        if end.strip().isdigit():
            page = int(end.strip())
            reported[p.style.name] += 1
            if normalize(label) not in printed.get(page,''):
                print('Index mismatch:', repr(label),page)
    print('Pages:',len(pdf.pages),'Index counts:',dict(reported),'Data pages:',target_pages)
for offset in range(0,len(images),12):
    sheet=Image.new('RGB',(1080,1180),'#e3e6ea')
    draw=ImageDraw.Draw(sheet)
    for i,file in enumerate(images[offset:offset+12]):
        x,y=(i%4)*270,(i//4)*390
        with Image.open(file) as image:
            sheet.paste(ImageOps.contain(image,(260,365)),(x+5,y+20))
        draw.text((x+7,y+4),file.stem,fill='black')
    sheet.save(work/f'review-{offset+1:03}.jpg',quality=87)
