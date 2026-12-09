import officialSupportLinks from '../../../config/support-channels.json';

export function isValidSupportChannelUrl(channel) {
  if (typeof channel.url !== 'string') return false;
  if (!channel.external) return /^\/(?!\/)/.test(channel.url) && !channel.url.includes('\\');
  const hosts = { zalo: ['zalo.me', 'oa.zalo.me'], telegram: ['t.me'], messenger: ['m.me', 'messenger.com', 'www.messenger.com', 'facebook.com', 'www.facebook.com'] };
  try {
    const url = new URL(channel.url);
    return url.protocol === 'https:' && !url.username && !url.password && !url.port && url.pathname.length > 1 && !!hosts[channel.id]?.includes(url.hostname);
  } catch { return false; }
}

export const supportChannels = [
  {
    id: "zalo",
    icon: "message",
    label: "Zalo",
    description: "Liên hệ qua Zalo",
    unavailableLabel: "Chưa cấu hình kênh Zalo",
    url: officialSupportLinks.zalo,
    enabled: true,
    external: true,
  },
  {
    id: "telegram",
    icon: "send",
    label: "Telegram",
    description: "Nhắn tin qua Telegram",
    unavailableLabel: "Chưa cấu hình Telegram",
    url: officialSupportLinks.telegram,
    enabled: true,
    external: true,
  },
  {
    id: "messenger",
    icon: "messages",
    label: "Messenger",
    description: "Trao đổi qua Messenger",
    unavailableLabel: "Chưa cấu hình Messenger",
    url: null,
    enabled: false,
    external: true,
  },
  {
    id: "consulting",
    icon: "headset",
    label: "Tư vấn dịch vụ",
    description: "Đến khu vực hỗ trợ tư vấn",
    url: "/#ho-tro",
    enabled: true,
    external: false,
  },
  {
    id: "faq",
    icon: "help",
    label: "Câu hỏi thường gặp",
    description: "Tra cứu hướng dẫn và giải đáp",
    url: "/huong-dan#faq",
    enabled: true,
    external: false,
  },
];
