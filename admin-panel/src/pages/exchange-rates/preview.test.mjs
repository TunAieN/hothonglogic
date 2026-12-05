import { test } from "node:test";
import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { fileURLToPath } from "node:url";
import { previewRate } from "./preview.ts";
const policy = { adjustment_mode: "fixed", adjustment_value: 100, rounding_step: 1, rounding_mode: "half_up" };
test("missing adjustment remains missing, explicit zero is valid", () => {
  assert.equal(previewRate(4009.03, { ...policy, adjustment_value: null }), null);
  assert.equal(previewRate(4009.03, { ...policy, adjustment_value: "" }), null);
  assert.equal(previewRate(4009.03, { ...policy, adjustment_value: 0 }).rounded, 4009);
});
test("fixed adjustment and rounding mirror backend examples", () => {
  assert.deepEqual(previewRate(4009.03, policy), { beforeRounding: 4109.03, rounded: 4109 });
  assert.equal(previewRate(4010.99, { ...policy, adjustment_value: 50 }).rounded, 4061);
});
test("percentage preview uses decimal values", () => {
  const p = { ...policy, adjustment_mode: "percent", adjustment_value: 2, rounding_step: 10 };
  assert.equal(previewRate(4010.99, p).rounded, 4090);
  assert.equal(previewRate(4010.99, { ...p, rounding_mode: "ceil" }).rounded, 4100);
  assert.equal(previewRate(4010.99, { ...p, rounding_mode: "floor" }).rounded, 4090);
});
test("HALF_UP boundary avoids floating point rounding errors", () => {
  assert.equal(previewRate("4000.4999", { ...policy, adjustment_value: 0 }).rounded, 4000);
  assert.equal(previewRate("4000.5000", { ...policy, adjustment_value: 0 }).rounded, 4001);
  assert.equal(previewRate("4000.5001", { ...policy, adjustment_value: 0 }).rounded, 4001);
});
test("supported increments, negative adjustments and invalid values", () => {
  for (const step of [1, 5, 10, 50, 100]) assert.ok(previewRate("4009.03", { ...policy, rounding_step: step }));
  assert.equal(previewRate(4009.03, { ...policy, adjustment_value: -100 }).rounded, 3909);
  for (const rate of [null, 0, -1, Infinity, NaN, "invalid"]) assert.equal(previewRate(rate, policy), null);
  assert.equal(previewRate(4009.03, { ...policy, adjustment_value: -10000 }), null);
  assert.equal(previewRate(4009.03, { ...policy, rounding_step: 3 }), null);
  assert.equal(previewRate(999999.99, policy), null);
});
test("preview matches the actual Laravel suggest method across 180 combinations without DB access", () => {
  const cases = [];
  for (const mode of ["fixed", "percent"]) for (const value of [0, 0.125, 2, -2, 50, 100])
    for (const step of [1, 5, 10, 50, 100]) for (const round of ["half_up", "ceil", "floor"])
      cases.push({ rate: "4009.030000", settings: { adjustment_mode: mode, adjustment_value: value, rounding_step: step, rounding_mode: round } });
  const autoload = fileURLToPath(new URL("../../../../logistics-backend/vendor/autoload.php", import.meta.url));
  const php = String.raw`require $argv[1]; $service = new App\Services\ExchangeRates\ExchangeRateSyncService; $out=[]; foreach(json_decode(stream_get_contents(STDIN),true) as $c) $out[]=$service->suggest($c['rate'],$c['settings']); echo json_encode($out);`;
  const result = spawnSync("php", ["-r", php, autoload], { input: JSON.stringify(cases), encoding: "utf8" });
  assert.equal(result.status, 0, result.stderr);
  const expected = JSON.parse(result.stdout);
  cases.forEach((c, i) => assert.equal(previewRate(c.rate, c.settings).rounded, Number(expected[i]), JSON.stringify(c)));
});
