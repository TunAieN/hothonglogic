import { useCallback, useEffect, useState } from 'react';
import { BACKEND_API_URL, getGraphqlAuthHeaders } from '../../providers/graphqlClient';
import type { Packet } from './components/PurchaseOwnershipPanel';

type IntakeDetails = Pick<Packet, 'assignment' | 'can_confirm' | 'can_setup_deposit' | 'confirmation_block_reason'>;

/** Read permissions and persisted audit without mounting the assignment form. */
export function usePurchaseIntake(orderId: string | undefined, revision: string) {
  const [generation, setGeneration] = useState(0);
  const [result, setResult] = useState<{key: string; packet?: IntakeDetails; error?: string}>();
  const key = `${orderId}:${revision}:${generation}`;
  const refetch = useCallback(() => setGeneration(value => value + 1), []);
  useEffect(() => {
    if (!orderId) return;
    const controller = new AbortController();
    let active = true;
    void (async () => {
      try {
        const response = await fetch(`${BACKEND_API_URL}/api/orders/${orderId}/purchase-owner`, {
          method: 'GET', headers: {...getGraphqlAuthHeaders(), Accept: 'application/json'}, signal: controller.signal,
        });
        const data = await response.json();
        if (!response.ok) throw new Error(data.message || 'Không tải được quyền và lịch sử tiếp nhận.');
        if (active) setResult({key, packet: data});
      } catch (error) {
        if (active) setResult({key, error: error instanceof Error ? error.message : 'Không tải được thông tin tiếp nhận.'});
      }
    })();
    return () => {active = false; controller.abort();};
  }, [orderId, key]);
  const current = result?.key === key ? result : undefined;
  return {packet: current?.packet, error: current?.error, refetch};
}

/** Explicit intake only. No risk/deposit/owner fields are sent by the browser. */
export async function receivePurchaseOrder(orderId: string, key: string) {
  const response = await fetch(`${BACKEND_API_URL}/api/orders/${orderId}/receive`, {
    method: 'POST', headers: {...getGraphqlAuthHeaders(), Accept: 'application/json', 'Content-Type': 'application/json'},
    body: JSON.stringify({idempotency_key: key}),
  });
  const data = await response.json();
  if (!response.ok) throw new Error(data.message || 'Không tiếp nhận được đơn. Vui lòng tải lại.');
  return data;
}
