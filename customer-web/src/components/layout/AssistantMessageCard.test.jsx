import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import AssistantMessageCard, { ChatbotAnswerRenderer } from './AssistantMessageCard.jsx';
import { displayText, formatMessageBlocks, messageCopyText } from './chatbotContentFormatter.js';
import { allowInlineLink, textLinks } from './chatbotPresentationLinks.js';

describe('chatbot answer presentation', () => {
  it('renders a price table with accessible headers and exact displayed amounts', () => {
    render(<ChatbotAnswerRenderer text={'| Tiền hàng | Phí mua hộ |\n| --- | --- |\n| 1.000.000đ | 3,5% |\n| 2.000.000đ | 2% |'} />);
    expect(screen.getByRole('table')).toBeVisible();
    expect(screen.getAllByRole('columnheader')).toHaveLength(2);
    expect(screen.getByRole('cell', { name: '3,5%' })).toBeVisible();
    expect(screen.getByRole('cell', { name: '2.000.000đ' })).toBeVisible();
  });
  it('keeps optional policy details collapsed while the direct answer stays visible', () => {
    render(<AssistantMessageCard message={{ text: 'Đặt cọc là khoản thanh toán trước.', cards: [{ title: 'Điều kiện chi tiết', collapsed: true, fields: { 'Hướng dẫn': 'Tra theo từng phiếu để xác nhận quyền thanh toán.' } }] }} />);
    expect(screen.getByText('Đặt cọc là khoản thanh toán trước.')).toBeVisible();
    expect(document.querySelector('details')).not.toHaveAttribute('open');
    fireEvent.click(screen.getByText('Xem thêm: Điều kiện chi tiết'));
    expect(screen.getByText('Tra theo từng phiếu để xác nhận quyền thanh toán.')).toBeInTheDocument();
  });
  it('renders explicit headings, bullets, sequential steps and original note/warning text', () => {
    render(<ChatbotAnswerRenderer text={'# Đăng ký\n\nNội dung gốc.\n\n## Thực hiện\n1. Mở biểu mẫu\n2. Kiểm tra thông tin\n\n- Họ tên\n- Email\n\nLưu ý: Mật khẩu theo hướng dẫn.\nCảnh báo: Không gửi OTP.'} />);
    expect(screen.getByRole('heading', { name: 'Đăng ký' })).toBeVisible();
    expect(screen.getAllByRole('list')).toHaveLength(2);expect(screen.getAllByRole('listitem')).toHaveLength(4);
    expect(screen.getByText('Không gửi OTP.')).toBeVisible();expect(screen.getByText('Lưu ý')).toBeVisible();
  });
  it('preserves numbers, Vietnamese and original sentence content when splitting dense prose', () => {
    const text='Số tiền là 1.234.567 ₫, cân nặng 0,800 kg. '+ 'Nội dung tiếng Việt đã xác minh, không thêm hoặc thay đổi dữ kiện. '.repeat(8);
    const blocks=formatMessageBlocks(text);expect(blocks.map(b=>b.text).join(' ').trim()).toBe(text.trim());
    expect(formatMessageBlocks('3. Bước thứ ba\n4. Bước thứ tư')[0]).toEqual({type:'ordered',start:3,items:['Bước thứ ba','Bước thứ tư']});
  });
  it('shows narrative fields full width without a table label and leaves data intact', () => {
    render(<AssistantMessageCard message={{text:'Kết quả nguồn',cards:[{title:'Hướng dẫn tài khoản',fields:{'Hướng dẫn':'Mở biểu mẫu để xem thông tin.','Số tiền':'1.234.567 ₫','Còn lại':'0 ₫'},url:'/dang-ky'}]}} />);
    expect(screen.getByText('Mở biểu mẫu để xem thông tin.')).toBeVisible();expect(document.querySelector('dt')?.textContent).not.toBe('Hướng dẫn');
    expect(screen.getByText('1.234.567 ₫')).toBeVisible();expect(screen.getByText('0 ₫')).toBeVisible();
  });
  it('links only real frontend routes or supplied safe source/action URLs', () => {
    render(<AssistantMessageCard message={{text:'Vào /dang-ky hoặc /quen-mat-khau. [Xấu](javascript:alert) [Ngoài](https://untrusted.example/path) /route-chua-co',sources:[null,{url:'https://evil.example',title:'Xấu'}]}} />);
    expect(screen.getAllByRole('link').some(a=>a.getAttribute('href')==='/dang-ky')).toBe(true);
    expect(document.querySelector('a[href^="javascript:"]')).toBeNull();expect(document.querySelector('a[href^="https://untrusted"]')).toBeNull();expect(document.querySelector('a[href="/route-chua-co"]')).toBeNull();
    expect(allowInlineLink('/dang-ky?redirect=https://evil.example')).toBe(false);expect(allowInlineLink('//evil.example')).toBe(false);
    expect(textLinks('Mở /dang-ky. /tai-khoan/gio-hang')).toHaveLength(2);
  });
  it('keeps supplied canonical action queries and official external link attributes', () => {
    render(<AssistantMessageCard message={{cards:[{title:'Bản nháp',fields:{'Hướng dẫn':'Kiểm tra rồi tự xác nhận.'},url:'/tai-khoan/ho-tro/?create=1&chat_handoff=example'},{title:'Zalo',type:'external',url:'https://zalo.me/0335832913'}]}} />);
    expect(screen.getByRole('link',{name:'Xem hướng dẫn đầy đủ'})).toHaveAttribute('href','/tai-khoan/ho-tro/?create=1&chat_handoff=example');
    const external=screen.getByRole('link',{name:'Liên hệ trực tiếp'});expect(external).toHaveAttribute('target','_blank');expect(external).toHaveAttribute('rel','noopener noreferrer');
  });
  it('expands and collapses very long lists while retaining their original numbering', () => {
    render(<ChatbotAnswerRenderer text={Array.from({length:20},(_,i)=>`${i+1}. Đoạn gốc ${i+1}`).join('\n')} />);
    const expand=screen.getByRole('button',{name:'Xem đầy đủ'});expect(expand).toHaveAttribute('aria-expanded','false');
    fireEvent.click(expand);expect(screen.getByRole('button',{name:'Thu gọn'})).toHaveAttribute('aria-expanded','true');
    expect(screen.getByText('Đoạn gốc 20')).toBeVisible();expect(document.querySelector('ol[start="6"]')).not.toBeNull();
    fireEvent.click(screen.getByRole('button',{name:'Thu gọn'}));expect(screen.getByText('Đoạn gốc 20')).not.toBeVisible();
  });
  it('never automatically folds explicit caveats or warnings', () => {
    render(<ChatbotAnswerRenderer text={'Nội dung gốc. '.repeat(220)+'\n\nCảnh báo: Cần kiểm tra điều kiện.'} />);
    expect(screen.queryByRole('button',{name:'Xem đầy đủ'})).toBeNull();expect(screen.getByText('Cần kiểm tra điều kiện.')).toBeVisible();
  });
  it('renders warning and note fields as readable full-width callouts', () => {
    render(<AssistantMessageCard message={{cards:[{title:'Thông tin',fields:{'Cảnh báo':'Giữ nguyên điều kiện này.','Lưu ý':'Đây là ghi chú gốc.'}}]}} />);
    expect(screen.getByText('Giữ nguyên điều kiện này.').closest('aside')).not.toBeNull();expect(screen.getByText('Đây là ghi chú gốc.').closest('aside')).not.toBeNull();expect(document.querySelector('dt')).toBeNull();
  });
  it('copies all original content, including folded text and card data', async () => {
    const writeText=vi.fn().mockResolvedValue(undefined);Object.defineProperty(navigator,'clipboard',{configurable:true,value:{writeText}});
    const message={text:'Nội dung **gốc**',cards:[{title:'Phiếu',fields:{'Tổng tiền':'1.234.567 ₫'},url:'/tai-khoan/thanh-toan-don/'}]};
    render(<AssistantMessageCard message={message} />);fireEvent.click(screen.getByRole('button',{name:'Sao chép câu trả lời'}));
    expect(await screen.findByText('Đã sao chép đầy đủ nội dung.')).toBeVisible();expect(writeText).toHaveBeenCalledWith(messageCopyText(message));expect(writeText.mock.calls[0][0]).toContain('1.234.567 ₫');
  });
  it('handles unavailable clipboard, missing fields, null cards and non-string data safely', async () => {
    Object.defineProperty(navigator,'clipboard',{configurable:true,value:undefined});
    render(<AssistantMessageCard message={{sources:[null],cards:[null,{}, {fields:{'Số không':0,'Cờ':false,'Dữ liệu':{name:'Mẫu'}}}]}} />);
    expect(screen.getAllByText('Thông tin từ hệ thống')).toHaveLength(2);expect(screen.getByText('0')).toBeVisible();expect(screen.getByText('false')).toBeVisible();
    fireEvent.click(screen.getByRole('button',{name:'Sao chép câu trả lời'}));expect(await screen.findByText(/Chưa sao chép được/)).toBeVisible();
    expect(displayText(null)).toBe('');
    expect(displayText({ internal_field: 'SQL private payload' })).not.toContain('internal_field');
    expect(displayText({ internal_field: 'SQL private payload' })).not.toContain('SQL');
  });
  it('escapes HTML instead of interpreting it and preserves contact callback behavior', () => {
    const contact=vi.fn();render(<AssistantMessageCard message={{text:'<script>alert(1)</script> **Nội dung**'}} onContact={contact} />);
    expect(screen.getByText('<script>alert(1)</script>')).toBeVisible();expect(document.querySelector('script')).toBeNull();
    fireEvent.click(within(screen.getByRole('navigation')).getByRole('button',{name:'Liên hệ nhân viên'}));expect(contact).toHaveBeenCalledTimes(1);
  });
});
