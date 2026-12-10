// Lang key parity check (CI): lang/lv.json ⇔ lang/ru.json, lang/admin/lv.json ⇔ lang/admin/ru.json and
// lang/roster/lv.json ⇔ lang/roster/ru.json (round 2 roster + CSV import strings) and lang/start/{lv,ru}.json
// (first-run strings, FIRSTRUN-001), lang/parking/{lv,ru}.json (R4 parking + design strings), lang/comms/{lv,ru}.json
// (round 5 house communication), lang/house/{lv,ru}.json (round 5: requests, stairwell log, water losses) and
// lang/neighbours/{lv,ru}.json (round 5 neighbour parking tools).
import { readFileSync } from 'node:fs';

let failed = false;

for (const dir of ['lang', 'lang/admin', 'lang/roster', 'lang/start', 'lang/parking', 'lang/comms', 'lang/house', 'lang/neighbours']) {
    const lv = Object.keys(JSON.parse(readFileSync(`${dir}/lv.json`, 'utf8')));
    const ru = Object.keys(JSON.parse(readFileSync(`${dir}/ru.json`, 'utf8')));
    const missingRu = lv.filter((k) => !ru.includes(k));
    const missingLv = ru.filter((k) => !lv.includes(k));

    if (missingRu.length || missingLv.length) {
        failed = true;
        console.error(`${dir}: missing in ru.json → ${missingRu.join(', ') || '—'}; missing in lv.json → ${missingLv.join(', ') || '—'}`);
    } else {
        console.log(`${dir}: ${lv.length} keys, LV = RU ✓`);
    }
}

process.exit(failed ? 1 : 0);
