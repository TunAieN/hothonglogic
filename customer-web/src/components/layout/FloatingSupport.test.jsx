import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import FloatingSupport from './FloatingSupport.jsx';
import { chatRequest } from '../../api/aiChat.js';
import { CustomerSessionContext } from '../auth/customerSessionContext.js';
import { isValidSupportChannelUrl } from '../../config/supportChannels.js';
vi.mock('../../api/aiChat.js', () => ({ chatRequest: vi.fn() }));
const renderWidget = (session = { status: 'guest' }) => render(<CustomerSessionContext.Provider value={session}><FloatingSupport /></CustomerSessionContext.Provider>);
const open = () => fireEvent.click(screen.getByRole('button', { name: 'Mở bảng hỗ trợ' }));
const enterChat = async () => { open(); fireEvent.click(screen.getByRole('button', { name: /Trò chuyện với trợ lý AI/ })); await waitFor(() => expect(screen.getByRole('textbox')).toBeEnabled()); };
beforeEach(() => { vi.clearAllMocks(); chatRequest.mockImplementation(async (_, action) => action === 'state' ? { enabled: true, messages: [] } : { message: { id: 'reply', role: 'assistant', text: 'Thông tin đã xác minh', cards: [] } }); });
describe('VietTrung Support', () => {
  it('preserves historical customer inline formatting and never auto-links untrusted customer URLs', async () => {
    chatRequest.mockResolvedValue({enabled:true,messages:[{id:'old-user',role:'user',text:'**Nội dung cũ** [Không tin cậy](javascript:alert)',cards:[]}]});
    renderWidget();await enterChat();
    const user=screen.getByRole('article',{name:'Bạn'});expect(user.querySelector('strong')).toHaveTextContent('Nội dung cũ');expect(user.querySelector('a')).toBeNull();
  });
  it('renders approved external contact cards safely and rejects arbitrary model card URLs', async () => {
    chatRequest.mockResolvedValue({ enabled: true, messages: [{ id: 'contact-answer', role: 'assistant', text: 'Các kênh liên hệ', cards: [
      { title: 'Zalo chính thức', type: 'external', fields: {}, url: 'https://zalo.me/0335832913' },
      { title: 'Đường dẫn không tin cậy', type: 'external', fields: {}, url: 'https://untrusted.example/support' },
    ] }] });
    renderWidget(); await enterChat();
    const link = screen.getByRole('link', { name: 'Liên hệ trực tiếp' });
    expect(link).toHaveAttribute('href', 'https://zalo.me/0335832913'); expect(link).toHaveAttribute('target', '_blank'); expect(link).toHaveAttribute('rel', 'noopener noreferrer');
    expect(document.querySelector('a[href="https://untrusted.example/support"]')).toBeNull();
  });
  it('rejects external lookalike hosts, credential URLs and unsafe schemes', () => {
    for (const url of ['https://zalo.me.evil.example/0335832913', 'https://zalo.me@evil.example/0335832913', 'javascript:alert(1)', 'http://zalo.me/0335832913']) expect(isValidSupportChannelUrl({ id: 'zalo', external: true, url })).toBe(false);
    expect(isValidSupportChannelUrl({ id: 'telegram', external: true, url: 'https://t.me/viettrungorder' })).toBe(true);
  });
  it('waits for session verification before enabling chat or loading public history', () => {
    renderWidget({ status: 'checking' }); open(); fireEvent.click(screen.getByRole('button', { name: /Trò chuyện với trợ lý AI/ }));
    expect(screen.getByRole('textbox')).toBeDisabled(); expect(chatRequest).not.toHaveBeenCalled();
  });
  it('enables official Zalo/Telegram links with secure new-tab attributes', () => {
    renderWidget(); open();
    for (const [name, url] of [['Zalo', 'https://zalo.me/0335832913'], ['Telegram', 'https://t.me/viettrungorder']]) {
      const link = screen.getByRole('link', { name: new RegExp(`^${name}`) });
      expect(link).toHaveAttribute('href', url); expect(link).toHaveAttribute('target', '_blank'); expect(link).toHaveAttribute('rel', 'noopener noreferrer');
    }
  });
  it('hides closed controls from keyboard navigation and supports Escape', async () => {
    renderWidget(); expect(screen.queryByRole('dialog')).toBeNull(); open(); fireEvent.keyDown(document, { key: 'Escape' }); expect(screen.queryByRole('dialog')).toBeNull();
  });
  it('preserves draft and conversation when going back and closing', async () => {
    renderWidget(); await enterChat(); fireEvent.change(screen.getByRole('textbox'), { target: { value: 'Bản nháp của tôi' } });
    fireEvent.click(screen.getByRole('button', { name: 'Quay lại menu hỗ trợ' })); fireEvent.click(screen.getByRole('button', { name: /Trò chuyện với trợ lý AI/ }));
    expect(screen.getByRole('textbox')).toHaveValue('Bản nháp của tôi');
    fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Đóng bảng hỗ trợ' })); open(); expect(screen.getByRole('textbox')).toHaveValue('Bản nháp của tôi');
  });
  it('sends a real quick action and renders assistant text', async () => {
    renderWidget(); await enterChat(); fireEvent.click(screen.getByRole('button', { name: 'Tra cứu đơn hàng', exact: true }));
    expect(await screen.findByText('Thông tin đã xác minh')).toBeVisible();
    expect(chatRequest).toHaveBeenCalledWith(false, 'messages', expect.objectContaining({ message: expect.stringContaining('đơn hàng'), request_id: expect.any(String) }), expect.any(AbortSignal));
  });
  it('shows error and retries the same id without duplicating user messages', async () => {
    chatRequest.mockImplementation(async (_, action) => { if (action === 'state') return { enabled: true, messages: [] }; throw new Error('Lỗi kết nối'); });
    renderWidget(); await enterChat(); fireEvent.click(screen.getByRole('button', { name: 'Tra cứu đơn hàng', exact: true }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Lỗi kết nối');
    const first = chatRequest.mock.calls.find(call => call[1] === 'messages')[2];
    fireEvent.click(screen.getByRole('button', { name: 'Thử gửi lại' })); await waitFor(() => expect(chatRequest.mock.calls.filter(call => call[1] === 'messages')).toHaveLength(2));
    expect(chatRequest.mock.calls.filter(call => call[1] === 'messages')[1][2]).toEqual(first);
  });
  it('renders verified financial cards and safe links without interpreting HTML', async () => {
    chatRequest.mockResolvedValue({ enabled: true, messages: [{ id: 'a', role: 'assistant', text: '<script>bad</script>', cards: [{ title: 'Ví và công nợ', fields: { 'Số dư': '1.234.567 ₫' }, url: '/tai-khoan/vi/' }] }] });
    renderWidget(); await enterChat(); expect(screen.getByText('1.234.567 ₫')).toBeVisible(); expect(screen.getByRole('link', { name: 'Xem chi tiết' })).toHaveAttribute('href', '/tai-khoan/vi/'); expect(screen.getByText('<script>bad</script>')).toBeVisible();
  });
  it('clears private messages and draft on account switch', async () => {
    chatRequest.mockResolvedValueOnce({ enabled: true, messages: [{ id: 'a', role: 'assistant', text: 'Thông tin riêng A', cards: [] }] });
    const view = renderWidget({ status: 'authenticated', account: { id: 1 } }); await enterChat(); expect(screen.getByText('Thông tin riêng A')).toBeVisible();
    view.rerender(<CustomerSessionContext.Provider value={{ status: 'guest' }}><FloatingSupport /></CustomerSessionContext.Provider>);
    await waitFor(() => expect(screen.queryByText('Thông tin riêng A')).toBeNull());
  });
});
