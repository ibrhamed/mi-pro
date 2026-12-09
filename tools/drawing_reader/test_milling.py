"""P7 check (docs/horus_asbuilt_port_spec_2026-12-09.md §2.7 layer 3): the copied xc.milling_model / xc.engineering_rules.

«extra» = written width + the AS trench width 0.20 x (cables + 1); «total» = the width itself, invalid below the trench;
a boring (HDD) segment has no milling; no written width = missing. Prints {"ok": true} or the failures; exit 0 / 1.
"""
import json
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
from xc.engineering_rules import section  # noqa: E402
from xc.milling_model import derive  # noqa: E402

fails = []


def check(name, got, want):
    if got != want:
        fails.append({'case': name, 'got': got, 'want': want})


trench = section('AS', 2, None, [], None)[0]
check('AS trench width for 2 cables', format(trench.normalize(), 'f'), '0.6')
check('extra 1 m + trench 0.6', derive('AS', 'new_trench', '1', 'extra', trench)['total'], '1.6')
check('total 1.2 m', derive('AS', 'new_trench', '1.2', 'total', trench)['total'], '1.2')
check('total below the trench', derive('AS', 'new_trench', '0.4', 'total', trench)['status'], 'invalid')
check('boring has no milling', derive('AS', 'boring', '1', 'extra', trench)['status'], 'not_applicable')
check('NG has no milling', derive('NG', 'new_trench', '1', 'extra', trench)['status'], 'not_applicable')
check('no written width', derive('AS', 'new_trench', None, 'extra', trench)['status'], 'missing_measurement')
check('zero width', derive('AS', 'new_trench', '0', 'extra', trench)['status'], 'no_milling')
check('semantics not chosen', derive('AS', 'new_trench', '1', None, trench)['status'], 'missing_semantics')
print(json.dumps({'ok': not fails, 'failures': fails}, ensure_ascii=False))
sys.exit(1 if fails else 0)
