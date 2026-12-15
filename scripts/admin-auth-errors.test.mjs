import test from 'node:test';
import assert from 'node:assert/strict';
import { graphqlRequest } from '../extension-src/api/graphqlClient.js';
import { login } from '../extension-src/api/authentication.js';
import { loginError } from '../extension-src/popup/login-panel.js';

test('Admin API differentiates HTTP, network, timeout, malformed responses and auth failures without exposing details', async () => {
    const original = globalThis.fetch;
    const request = () => graphqlRequest({endpoint:'http://fixture.invalid/graphql',query:'query { __typename }'});
    try {
        for (const [status, expected] of [[404,/Không tìm thấy API/],[405,/Không tìm thấy API/],[429,/quá nhiều/],[500,/Máy chủ gặp lỗi/],[503,/không khả dụng/],[401,/hết hạn/],[403,/chưa có quyền/]]) {
            globalThis.fetch = async () => ({ok:false,status,json:async()=>{throw new SyntaxError('private response content');}});
            await assert.rejects(request(), e => { assert.match(loginError(e),expected);assert.equal(loginError(e).includes('private'),false);return true; });
        }
        for (const payload of [null,[],{}, {data:{},errors:'bad'}, {data:{},errors:[{}]}]) {
            globalThis.fetch=async()=>({ok:true,status:200,json:async()=>payload});
            await assert.rejects(request(),e=>{assert.equal(e.code,'INVALID_RESPONSE');assert.match(loginError(e),/không hợp lệ/);return true;});
        }
        globalThis.fetch=async()=>({ok:true,status:200,json:async()=>{throw new SyntaxError('private HTML');}});
        await assert.rejects(request(),e=>{assert.match(loginError(e),/không hợp lệ/);return true;});
        for (const [name, code, pattern] of [['TimeoutError','REQUEST_TIMEOUT',/quá chậm/],['TypeError','BACKEND_UNREACHABLE',/Không kết nối được Backend/]]) {
            globalThis.fetch=async()=>{const error=new Error('private network detail');error.name=name;throw error;};
            await assert.rejects(request(),e=>{assert.equal(e.code,code);assert.match(loginError(e),pattern);return true;});
        }
        for (const [message, pattern] of [['Invalid credentials.',/chưa đúng/],['Internal server error',/Máy chủ gặp lỗi/],['Unauthenticated.',/hết hạn/],['Tài khoản của bạn đang tạm khóa.',/bị khóa/],['Tài khoản này đã ngừng hoạt động.',/vô hiệu hóa/]]) {
            globalThis.fetch=async()=>({ok:true,status:200,json:async()=>({errors:[{message}]})});
            await assert.rejects(request(),e=>{assert.match(loginError(e),pattern);return true;});
        }
        globalThis.fetch=async()=>({ok:true,status:200,json:async()=>({data:{login:null}})});
        await assert.rejects(login({endpoint:'http://fixture.invalid',email:'fixture@example.invalid',password:'fixture-only'}),e=>{assert.equal(e.code,'INVALID_RESPONSE');return true;});
    } finally { globalThis.fetch=original; }
});
