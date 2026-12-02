"""Summarize recorded QA evidence. Does not connect to a database."""
from pathlib import Path
import json

root = Path(__file__).resolve().parents[2]
directory = root / '.codex-artifacts/sc-reg-02-20261202'
runs = directory / 'runs'


def summarize(records):
    rows = []
    for scenario, values in sorted(records.items()):
        finals = [v['final'] for v in values if 'final' in v]
        rows.append({'scenario': scenario, 'runs': len(values),
                     'pass': sum(v['outcome'] == 'PASS' for v in values),
                     'fail': sum(v['outcome'] != 'PASS' for v in values),
                     'started_utc': min(v['started_utc'] for v in values),
                     'ended_utc': max(v['ended_utc'] for v in values),
                     'intent_states': sorted({f['intent']['status'] for f in finals}),
                     'voucher_states': sorted({f['voucher']['status'] for f in finals}),
                     'paid_amounts': sorted({f['voucher']['paid_amount'] for f in finals}),
                     'transaction_counts': sorted({len(f['transactions']) for f in finals}),
                     'event_counts': sorted({len(f['events']) for f in finals}),
                     'event_states': sorted({e['status'] for f in finals for e in f['events']}),
                     'reconciliation_reasons': sorted({e['reconciliation_reason'] for f in finals for e in f['events'] if e['reconciliation_reason']}),
                     'ledger_counts': sorted({len(f['ledger']) for f in finals}),
                     'worker_source_hashes': sorted({w['source_sha256'] for v in values for w in v.get('workers', [])}),
                     'legacy_alias_probe': any(w.get('legacy_alias_probe', False) for v in values for w in v.get('workers', []))})
    return rows


comparison = []
for label in ['A-normalized-before', 'B-normalized-before', 'C-normalized-before']:
    values = json.loads((runs / (label + '-distinct.json')).read_text(encoding='utf-8'))
    comparison.append({'version': label, 'runs': len(values),
                       'unhandled_deadlocks': sum(any('1213' in w.get('error', {}).get('message', '') for w in v.get('workers', [])) for v in values),
                       'paid': sum(v.get('final', {}).get('voucher', {}).get('status') == 'paid' for v in values),
                       'missing_bank_events': sum(len(v.get('final', {}).get('events', [])) != 2 for v in values)})
working = {}
for path in runs.glob('C-fixed20-*.json'):
    values = json.loads(path.read_text(encoding='utf-8'))
    if values[0]['scenario'] != 'deposit':
        working[values[0]['scenario']] = values
for path in runs.glob('C-final-deposit-v2-*.json'):
    values = json.loads(path.read_text(encoding='utf-8'))
    working[values[0]['scenario']] = values
candidate = {}
for path in runs.glob('candidate-final20-*.json'):
    values = json.loads(path.read_text(encoding='utf-8'))
    candidate[values[0]['scenario']] = values
result = {'comparison': comparison, 'working_tree_affected_retests': summarize(working),
          'candidate_final': summarize(candidate),
          'note': 'Working-tree deposit rows use the affected retest after mutex/read-view correction; candidate rows come from one full run of final packaged source.'}
(directory / 'summary.json').write_text(json.dumps(result, indent=2, ensure_ascii=False), encoding='utf-8')
print(json.dumps({'comparison': comparison, 'working_runs': sum(len(v) for v in working.values()),
                  'candidate_runs': sum(len(v) for v in candidate.values()),
                  'candidate_failures': sum(v['outcome'] != 'PASS' for values in candidate.values() for v in values)}, indent=2))
