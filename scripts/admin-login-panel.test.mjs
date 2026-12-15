import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM } from '../customer-web/node_modules/jsdom/lib/api.js';
import { initializeLoginPanel, verifyStaff, loginError } from '../extension-src/popup/login-panel.js';
import { graphqlRequest } from '../extension-src/api/graphqlClient.js';

test('runtime admission 503 keeps its safe code and displays a server-pause message', async () => {
    const original = globalThis.fetch;
    globalThis.fetch = async () => ({ok:false,status:503,json:async()=>({code:'RUNTIME_ADMISSION_PAUSED',reason:'supervisor_not_ready'})});
    try {
        await assert.rejects(graphqlRequest({endpoint:'http://fixture.invalid',query:'query { __typename }'}), e => {
            assert.equal(e.status,503);assert.equal(e.code,'RUNTIME_ADMISSION_PAUSED');
            assert.match(loginError(e),/tạm ngưng tiếp nhận/);
            assert.equal(loginError(e).includes('supervisor'),false);
            return true;
        });
    } finally { globalThis.fetch = original; }
});

test('inline login validates, masks passwords, prevents duplicates, verifies staff before saving and preserves existing DOM state', async () => {
    const dom = new JSDOM(readFileSync(new URL('../extension-src/popup/popup.html', import.meta.url), 'utf8'));
    const originalFetch = globalThis.fetch;
    globalThis.document = dom.window.document;
    const $ = id => document.getElementById(id), settle = async () => { for (let i=0;i<8;i++) await new Promise(r=>setTimeout(r,0)); };
    const saved = [], requests = [];
    let mode = 'invalid', pending;
    const user = { id:'qa-fixture', name:'Fixture', status:'active', role:{key:'staff',permissions:['orders.create']} };
    globalThis.fetch = async (_, options) => {
        const body = JSON.parse(options.body); requests.push(body.query);
        if (mode === 'network') throw new Error('private technical detail');
        if (body.query.includes('mutation Logout')) return {ok:true,json:async()=>({data:{logout:true}})};
        if (body.query.includes('mutation Login')) {
            if (mode === 'invalid') return {ok:true,json:async()=>({errors:[{message:'Invalid credentials.'}]})};
            await new Promise(resolve=>{pending=resolve;});
            return {ok:true,json:async()=>({data:{login:{access_token:'fixture-token',user:{id:user.id}}}})};
        }
        return {ok:true,json:async()=>({data:{me: mode === 'forbidden' ? {...user,role:{permissions:[]}} : user}})};
    };
    try {
        const panel = initializeLoginPanel({getEndpoint:()=> 'http://fixture.invalid',onAuthenticated: async (...args)=>saved.push(args)});
        $('note').value='giữ ghi chú';$('quantity').value='3';
        panel.open(); assert.equal($('loginPanel').hidden,false);
        const submit=()=> $('staffLoginForm').dispatchEvent(new dom.window.Event('submit',{cancelable:true}));
        submit();assert.match($('loginError').textContent,/nhập email/);assert.equal(requests.length,0);
        $('staffEmail').value='invalid';submit();assert.match($('loginError').textContent,/hợp lệ/);
        $('staffEmail').value='fixture@example.invalid';submit();assert.match($('loginError').textContent,/nhập mật khẩu/);
        $('staffPassword').value='fixture-password';$('togglePassword').click();assert.equal($('staffPassword').type,'text');$('togglePassword').click();assert.equal($('staffPassword').type,'password');
        submit();await settle();assert.match($('loginError').textContent,/chưa đúng/);assert.equal(saved.length,0);assert.equal($('staffPassword').value,'');
        mode='network';$('staffPassword').value='fixture';submit();await settle();assert.match($('loginError').textContent,/Không kết nối/);assert.equal($('loginError').textContent.includes('technical'),false);
        mode='forbidden';$('staffPassword').value='fixture';submit();await settle();const count=requests.length;submit();assert.equal(requests.length,count);pending();await settle();assert.match($('loginError').textContent,/chưa có quyền/);assert.equal(saved.length,0);
        mode='valid';$('staffPassword').value='fixture';submit();await settle();pending();await settle();assert.equal(saved.length,1);assert.equal($('loginPanel').hidden,true);assert.equal($('note').value,'giữ ghi chú');assert.equal($('quantity').value,'3');assert.equal($('staffPassword').value,'');
        panel.open();$('staffPassword').value='fixture';submit();await settle();panel.close();pending();await settle();assert.equal(saved.length,1);
        assert.throws(()=>verifyStaff({...user,status:'locked'}),/ACCOUNT_LOCKED/);
        assert.throws(()=>verifyStaff({...user,status:'inactive'}),/ACCOUNT_INACTIVE/);
        assert.throws(()=>verifyStaff({...user,role:{key:'china_warehouse_partner',permissions:['all']}}),/STAFF_FORBIDDEN/);
        assert.match(loginError(new Error('Unauthenticated.')),/hết hạn/);
    } finally { globalThis.fetch=originalFetch;delete globalThis.document;dom.window.close(); }
});
