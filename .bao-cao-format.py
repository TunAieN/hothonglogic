from pathlib import Path
import re

from docx import Document
from docx.oxml import OxmlElement
from docx.oxml.ns import qn
from docx.shared import Pt

source = Path('C:/Users/84335/Downloads/Bao_cao_DATN.docx')
output = Path('OUTPUT/Bao_cao_DATN_da_chinh.docx')
output.parent.mkdir(exist_ok=True)
doc = Document(source)
paragraphs = doc.paragraphs
start = next(i for i,p in enumerate(paragraphs) if p.style.name == 'Heading 1' and p.text.strip() == 'TÀI LIỆU THAM KHẢO')
stop = next(i for i in range(start+1,len(paragraphs)) if paragraphs[i].style.name == 'Heading 1')
for p in paragraphs[start:stop]:
    p._p.getparent().remove(p._p)

external_labels = {
    4: 'OMG UML 2.5.1',
    5: 'tài liệu xác thực Laravel 10.x',
    6: 'tài liệu GraphQL Foundation',
    7: 'tài liệu về khóa ngoại của MySQL 8.4',
    8: 'tài liệu về giao dịch của Laravel 10.x',
}
citation = re.compile(r'[ \u00a0]*\[([1-8])\](?:(?:\s*[,–—-]\s*|\s+)\[[1-8]\])*')


def clean_citations(p):
    nodes = p._p.xpath('.//w:t')
    text = ''.join(x.text or '' for x in nodes)
    for match in reversed(list(citation.finditer(text))):
        nums = [int(n) for n in re.findall(r'\[([1-8])\]', match[0])]
        protected = [external_labels[n] for n in dict.fromkeys(nums) if n in external_labels]
        replacement = ' (' + ', '.join(protected) + ')' if protected else ''
        first, last = match.span()
        if not replacement and text[first-1:first] == '.' and text[last:last+1] == '.':
            last += 1
        offset = 0
        for node in nodes:
            piece = node.text or ''
            end = offset+len(piece)
            if offset < last and end > first:
                left, right = max(0,first-offset), min(len(piece),last-offset)
                node.text = piece[:left] + (replacement if offset <= first < end else '') + piece[right:]
                if node.text and (node.text[0].isspace() or node.text[-1].isspace()):
                    node.set(qn('xml:space'), 'preserve')
            offset = end


regular = {'Normal', 'Heading 2', 'Heading 3', 'Caption', 'Report Table', 'Report Source',
           'Report Index', 'Report Equation', 'toc 1', 'toc 2', 'toc 3', 'table of figures'}
for style in doc.styles:
    if style.name in regular or style.name == 'Heading 1':
        style.font.name = 'Times New Roman'
        style.font.size = Pt(14 if style.name == 'Heading 1' else 13)
        fonts = style.element.get_or_add_rPr().rFonts
        for key in list(fonts.attrib):
            fonts.attrib.pop(key)
        for name in ('ascii','hAnsi','eastAsia','cs'):
            fonts.set(qn('w:'+name),'Times New Roman')


def normalize_paragraph(p):
    if p.style.name not in regular and p.style.name != 'Heading 1':
        return
    if not p.style.name.startswith('toc ') and p.style.name != 'table of figures':
        clean_citations(p)
    for rpr in p._p.xpath('.//w:rPr'):
        for tag in ('w:sz','w:szCs'):
            for size in rpr.findall(qn(tag)):
                rpr.remove(size)


for p in doc.paragraphs:
    normalize_paragraph(p)
paragraphs = doc.paragraphs
for i,p in enumerate(paragraphs):
    if p.style.name == 'Heading 3' and p.text.startswith('3.7.2 '):
        p.paragraph_format.keep_with_next = True
        paragraphs[i+1].paragraph_format.keep_together = True
        paragraphs[i+1].paragraph_format.keep_with_next = True
        paragraphs[i+2].paragraph_format.keep_together = True
    if p.style.name == 'Heading 3' and p.text.startswith('2.5.5 '):
        p.paragraph_format.keep_with_next = True
        paragraphs[i+1].paragraph_format.keep_with_next = True
        paragraphs[i+2].paragraph_format.keep_with_next = False
for t in doc.tables[1:]:
    pr = t._tbl.tblPr
    for old in pr.findall(qn('w:tblBorders')):
        pr.remove(old)
    borders = OxmlElement('w:tblBorders')
    for side in ('top','left','bottom','right','insideH','insideV'):
        border = OxmlElement('w:'+side)
        for attribute,value in {'val':'single','sz':'4' if side.startswith('inside') else '6','color':'000000','space':'0'}.items():
            border.set(qn('w:'+attribute),value)
        borders.append(border)
    pr.insert_element_before(borders,'w:shd','w:tblLayout','w:tblCellMar','w:tblLook')
    for rules in t._tbl.xpath('.//w:tcPr/w:tcBorders|.//w:tblPrEx/w:tblBorders'):
        rules.getparent().remove(rules)
    for row in t.rows:
        for cell in row.cells:
            for p in cell.paragraphs:
                normalize_paragraph(p)
doc.save(output)
print(f'{len(doc.tables)-1} content tables; references removed: {stop-start-1}')
