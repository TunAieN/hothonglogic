import { expect, it } from 'vitest';
import { journeyEvents, journeySteps, latestRealEventKey } from './trackingJourneyPresentation.js';

const event = (key, occurred_at, kind = 'event') => ({ key, occurred_at, kind, label: key });

it('sorts every event by its saved timestamp without mutating history or treating an estimate as latest', () => {
  const events = [event('batch_eta', '2026-12-09'), event('seller_dispatched', '2026-12-02T07:00:00Z'), event('vn_received_1', '2026-12-02T02:24:00Z'), event('tracking_recorded', '2026-12-02T02:17:00Z'), event('unknown', null)];
  events[0].kind = 'estimate';
  const original = structuredClone(events);
  expect(journeyEvents(events).map((row) => row.key)).toEqual(['tracking_recorded', 'vn_received_1', 'seller_dispatched', 'batch_eta', 'unknown']);
  expect(latestRealEventKey(events)).toBe('seller_dispatched');
  expect(events).toEqual(original);
});

it('keeps missing predecessors pending and never uses an ETA or batch arrival as proof of warehouse receipt', () => {
  const steps = journeySteps([event('tracking_recorded', '2026-12-01'), event('batch_departed', '2026-12-02'), event('batch_eta', '2026-12-09', 'estimate'), event('batch_arrived', '2026-12-03')]);
  expect(steps.map((step) => step.state)).toEqual(['done', 'pending', 'pending', 'current', 'pending', 'pending']);
  expect(journeySteps([event('cn_received', '2026-12-02', 'estimate')]).every((step) => step.state === 'pending')).toBe(true);
});

it('uses a real VN scan and explicitly recorded delivery completion without fabricating dates', () => {
  const events = [event('vn_scanned_2', '2026-12-02')];
  expect(journeySteps(events)[4].state).toBe('current');
  const steps = journeySteps(events, { status: { key: 'delivered' } });
  expect(steps[5]).toMatchObject({ state: 'done', terminal: true, event: undefined });
  expect(steps[0].state).toBe('pending');
  expect(journeySteps([], { domestic_delivery: { status: 'cancelled' } })[5].state).toBe('pending');
});
