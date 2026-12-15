export const authPaths = { login: "/dang-nhap", register: "/dang-ky" };

export function normalizePath(pathname) {
  return pathname.replace(/\/+$/, "") || "/";
}

export function getAuthMode(pathname) {
  const path = normalizePath(pathname);
  if (path === authPaths.login) return "login";
  if (path === authPaths.register) return "register";
  return null;
}

export function getAuthLocation() {
  const mode = getAuthMode(window.location.pathname);
  const background = mode && window.history.state?.customerAuthBackground;
  return {
    mode,
    background,
    pathname: mode ? background?.pathname ?? "/" : normalizePath(window.location.pathname),
    initialTitle: mode ? background?.title ?? "VietTrung Order | Nhập hàng Trung Quốc" : document.title,
  };
}
