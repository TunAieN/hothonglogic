import {expect,test} from 'vitest';
import {staffCheckoutError} from '../src/pages/external-orders/staffCheckoutErrors';
test('business errors and field validation remain readable without request or query details',()=>{
 expect(staffCheckoutError({response:{errors:[{message:'Địa chỉ không thuộc khách hàng.'}]}})).toBe('Địa chỉ không thuộc khách hàng.');
 expect(staffCheckoutError({response:{errors:[{message:'Validation failed',extensions:{validation:{customer_id:['Vui lòng chọn khách hàng.']}}}]}})).toBe('Vui lòng chọn khách hàng.');
});
test('internal errors show support reference without SQL, trace, token or GraphQL payload',()=>{
 const result=staffCheckoutError({response:{errors:[{message:'SQLSTATE SELECT token secret FROM private',extensions:{reference:'STAFF-123456'}}]}});
 expect(result).toContain('STAFF-123456');expect(result).toContain('Bản nháp');expect(result).not.toMatch(/SQLSTATE|SELECT|secret|private/);
 expect(staffCheckoutError(new Error('Internal server error: {"request":{"query":"mutation"}}'))).not.toContain('mutation');
});
test('lost responses instruct checking saved order before retrying',()=>{expect(staffCheckoutError(new Error('Failed to fetch'))).toContain('đối chiếu trạng thái đơn');});
