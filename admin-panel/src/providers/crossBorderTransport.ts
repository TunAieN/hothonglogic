import { BACKEND_API_URL, getGraphqlAuthHeaders } from "./graphqlClient";

export async function crossBorderRequest<T>(path: string, method = "GET", body?: unknown, signal?: AbortSignal): Promise<T> {
  const response = await fetch(`${BACKEND_API_URL}/api/${path}`, {
    method, signal, headers: { Accept: "application/json", "Content-Type": "application/json", ...getGraphqlAuthHeaders() },
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  const data = await response.json().catch(() => ({}));
  if (!response.ok) {
    throw new Error(data.message || "Không thể thực hiện thao tác vận chuyển. Vui lòng tải lại.");
  }
  return data as T;
}
