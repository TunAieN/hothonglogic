import { afterEach, describe, expect, it, vi } from 'vitest';
import { chatRequest } from './aiChat.js';

const requestId = '5d71ea70-5dc6-4d08-83d6-b8459896aa47';
const body = { message: 'giới thiệu về bạn', request_id: requestId };
function response(status, data = {}, headers = {}) {
  return { ok: status >= 200 && status < 300, status, headers: { get: key => headers[key] ?? null }, json: async () => data };
}
afterEach(() => vi.unstubAllGlobals());

describe('chat transport without automatic retries', () => {
  it.each([
    [401, 'Phiên hỗ trợ'], [403, 'không có quyền'], [419, 'Phiên xác thực'],
    [429, 'giới hạn'], [500, 'đang gặp lỗi'], [502, 'bị gián đoạn'],
    [503, 'chưa sẵn sàng'], [504, 'quá thời gian'],
  ])('maps HTTP%s without exposing upstream bodies or repeating the request', async (status, text) => {
    const fetch = vi.fn().mockResolvedValueOnce(response(204)).mockResolvedValueOnce(response(status, { message: 'secret provider payload', correlation_id: requestId }, { 'Retry-After': '25' }));
    vi.stubGlobal('fetch', fetch);
    const error = await chatRequest(false, 'messages', body).catch(error => error);
    expect(error.message).toContain(text);
    expect(error.message).not.toContain('secret');
    expect(error).toMatchObject({ status, requestId, correlationId: requestId, retryAfterSeconds: 25 });
    expect(fetch).toHaveBeenCalledTimes(2); // CSRF + exactly one chat request.
  });

  it('handles Apache HTML502 and permits explicit retry with the same request ID', async () => {
    const html = response(502); html.json = async () => { throw new SyntaxError('HTML'); };
    const fetch = vi.fn().mockResolvedValueOnce(response(204)).mockResolvedValueOnce(html)
      .mockResolvedValueOnce(response(204)).mockResolvedValueOnce(response(200, { message: { text: 'mock', cards: [] }, replayed: true }));
    vi.stubGlobal('fetch', fetch);
    await expect(chatRequest(false, 'messages', body)).rejects.toMatchObject({ status: 502, requestId });
    expect(await chatRequest(false, 'messages', body)).toHaveProperty('replayed', true);
    expect(JSON.parse(fetch.mock.calls[1][1].body).request_id).toBe(requestId);
    expect(JSON.parse(fetch.mock.calls[3][1].body).request_id).toBe(requestId);
    expect(fetch).toHaveBeenCalledTimes(4);
  });

  it('stops before sending a message if CSRF fails', async () => {
    const fetch = vi.fn().mockResolvedValue(response(419)); vi.stubGlobal('fetch', fetch);
    await expect(chatRequest(true, 'messages', body)).rejects.toMatchObject({ status: 419 });
    expect(fetch).toHaveBeenCalledTimes(1);
  });

  it('distinguishes network failure and preserves abort for the existing timeout UI', async () => {
    const fetch = vi.fn().mockRejectedValue(new TypeError('Failed to fetch')); vi.stubGlobal('fetch', fetch);
    await expect(chatRequest(false, 'state')).rejects.toMatchObject({ status: 0 });
    const abort = new DOMException('Aborted', 'AbortError'); fetch.mockRejectedValue(abort);
    await expect(chatRequest(false, 'state')).rejects.toBe(abort);
    expect(fetch).toHaveBeenCalledTimes(2);
  });

  it.each([false, true])('keeps same-origin, credentials and multi-turn request bodies for authenticated=%s', async authenticated => {
    document.cookie = 'XSRF-TOKEN=encoded%3Dtoken';
    const fetch = vi.fn().mockResolvedValue(response(200, { message: { text: 'mock', cards: [] } })); vi.stubGlobal('fetch', fetch);
    await chatRequest(authenticated, 'messages', body);
    const followup = { message: 'còn phí dịch vụ thì sao?', request_id: '3035fd0b-10c6-4d90-9478-2e66f5554477' };
    await chatRequest(authenticated, 'messages', followup);
    expect(fetch.mock.calls[1][0]).toBe(`/customer-portal/${authenticated ? 'chat' : 'public-chat'}/messages`);
    expect(fetch.mock.calls[1][1]).toMatchObject({ credentials: 'include', cache: 'no-store', headers: { 'X-XSRF-TOKEN': 'encoded=token' } });
    expect(JSON.parse(fetch.mock.calls[3][1].body)).toEqual(followup);
  });
});
