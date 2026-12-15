import { expect, test } from 'vitest';
import { packingReference, validatePacking } from '../src/pages/cn-batches/packingValidation';

const pkg = (x=10,y=10,z=10) => ({id:'qa',weight:1,actual_length:x,actual_width:y,actual_height:z});
const fields = (x=10,y=10,z=10) => ({packaging_type:'carton' as const,transport_container_count:1,actual_batch_weight:1.1,package_material_weight:0.1,actual_length:x,actual_width:y,actual_height:z});
test.each([
  [10,10,1,false], [10,10,10,true], [12,12,12,true],
])('cube into %sx%sx%s valid=%s', (x,y,z,valid) => {
  expect(Object.keys(validatePacking(fields(x,y,z),[pkg()],true)).length===0).toBe(valid);
});
test('rotation is allowed; equal volume does not guarantee containment', () => {
  expect(validatePacking(fields(30,10,20),[pkg(10,20,30)],true)).toEqual({});
  expect(validatePacking(fields(60,10,10),[pkg(10,20,30)],true).actual_height).toMatch(/xoay/);
});
test('sums original volumes, never rounded stored volume or container count', () => {
  const packages=[pkg(),{...pkg(),id:'qa2'}];
  expect(packingReference(packages)).toEqual({weight:2,volume:2000});
  const multiple={...fields(),transport_container_count:2,actual_batch_weight:2.1};
  expect(validatePacking(multiple,packages,true).actual_height).toBeTruthy();
  expect(validatePacking({...multiple,actual_height:20},packages,true)).toEqual({});
  expect(validatePacking({...fields(60,10,10),transport_container_count:2},[pkg(10,20,30)],true)).toEqual({});
});
test.each([0,-1,NaN,Infinity,0.001])('rejects invalid dimension %s', value => {
  expect(validatePacking({...fields(),actual_height:value},[pkg()],true).actual_height).toBeTruthy();
});
test.each([0,-1,1.5,Infinity])('rejects invalid container count %s', value => {
  expect(validatePacking({...fields(),transport_container_count:value},[pkg()],true).transport_container_count).toBeTruthy();
});
test('gross includes material and must cover goods plus material', () => {
  expect(validatePacking({...fields(),actual_batch_weight:0.9},[pkg()],true).actual_batch_weight).toBeTruthy();
  expect(validatePacking({...fields(),actual_batch_weight:1},[pkg()],true).actual_batch_weight).toBeTruthy();
  expect(validatePacking({...fields(),package_material_weight:-0.1},[pkg()],true).package_material_weight).toBeTruthy();
  expect(validatePacking(fields(),[pkg()],true)).toEqual({});
});
test('missing originals do not become zero; incomplete drafts remain incomplete', () => {
  expect(validatePacking(fields(),[{...pkg(),actual_length:undefined}],true).actual_length).toBeTruthy();
  expect(validatePacking(fields(),[{...pkg(),weight:undefined}],true).actual_batch_weight).toBeTruthy();
  expect(validatePacking({},[pkg()])).toEqual({});
  expect(Object.keys(validatePacking({},[pkg()],true))).toHaveLength(7);
});
