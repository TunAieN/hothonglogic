import { beforeEach, expect, it } from 'vitest';
import { financialActionIntent, completeFinancialIntention } from '../src/pages/support-center/financialActionIntent';
beforeEach(()=>sessionStorage.clear());
it('replays an exact refund intention after reload despite a regenerated legacy form key',()=>{
 const first=financialActionIntent(7,'refund-propose',{amount_vnd:309000,source:12,idempotency_key:'legacy-before'});
 const retry=financialActionIntent(7,'refund-propose',{idempotency_key:'legacy-after',source:12,amount_vnd:309000});
 expect(retry.idempotency_key).toBe(first.idempotency_key);
 expect(financialActionIntent(7,'refund-propose',{amount_vnd:309001,source:12}).idempotency_key).not.toBe(first.idempotency_key);
});
it('separates operations and allows a confirmed new intention only after clearing it',()=>{
 const first=financialActionIntent(7,'refund-propose',{amount_vnd:1});
 expect(financialActionIntent(7,'refund-execute',{amount_vnd:1}).idempotency_key).not.toBe(first.idempotency_key);
 completeFinancialIntention(7,'refund-propose');
 expect(financialActionIntent(7,'refund-propose',{amount_vnd:1}).idempotency_key).not.toBe(first.idempotency_key);
});
