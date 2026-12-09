// Real UI regression. Requires an explicitly selected isolated QA server/database.
// Example: CHATBOT_QA_BASE=http://127.0.0.1:5176 CHATBOT_QA_FIXTURE=<json>
// CHATBOT_QA_PASSWORD=<synthetic password> PLAYWRIGHT_MODULE=<module URL> node this-file
import assert from 'node:assert/strict';
import {readFile,writeFile} from 'node:fs/promises';
const base=new URL(process.env.CHATBOT_QA_BASE || '');
assert(['127.0.0.1','localhost'].includes(base.hostname),'Only loopback QA servers are supported');
assert(process.env.CHATBOT_QA_FIXTURE && process.env.CHATBOT_QA_PASSWORD && process.env.PLAYWRIGHT_MODULE,'Explicit QA fixture, password and Playwright module required');
const fixture=JSON.parse(await readFile(process.env.CHATBOT_QA_FIXTURE,'utf8'));
assert.equal(fixture.identity.db,'logistics_system_test');assert.equal(Number(fixture.identity.port),3311);
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE);
const browser=await chromium.launch({headless:true,...(process.env.CHROME_BINARY?{executablePath:process.env.CHROME_BINARY}:{})});
const evidence=[];
async function ask(page,message){
 const before=await page.getByRole('article',{name:'Trợ lý AI',exact:true}).count();
 await page.getByRole('textbox',{name:'Nhập câu hỏi cho trợ lý AI'}).fill(message);
 const [response]=await Promise.all([page.waitForResponse(r=>r.url().endsWith('/messages')&&r.request().method()==='POST',{timeout:150000}),page.getByRole('button',{name:'Gửi câu hỏi',exact:true}).click()]);
 assert.equal(response.status(),200);const body=await response.json();
 await page.waitForFunction(({before,title})=>{const articles=document.querySelectorAll('article[aria-label="Trợ lý AI"]');return articles.length>before&&articles[articles.length-1].textContent.includes(title)}, {before,title:body.message.cards[0]?.title||body.message.text}, {timeout:10000});
 await page.getByRole('log').evaluate(log=>{log.scrollTop=log.scrollHeight});
 assert(!Object.hasOwn(body.message,'_references'));return body.message;
}
try{
 for(const side of ['a','b']){
  const own=fixture.fixtures[side],other=fixture.fixtures[side==='a'?'b':'a'];
  const context=await browser.newContext({viewport:{width:390,height:844}});const page=await context.newPage();
  await page.goto(new URL('/dang-nhap',base).href);
  await page.getByRole('textbox',{name:'Email',exact:true}).fill(own.email);
  await page.getByRole('textbox',{name:'Mật khẩu',exact:true}).fill(process.env.CHATBOT_QA_PASSWORD);
  await page.getByRole('button',{name:'Đăng nhập',exact:true}).click();await page.waitForURL('**/tai-khoan');
  await page.getByRole('button',{name:'Mở bảng hỗ trợ',exact:true}).click();await page.getByRole('button',{name:/Trò chuyện với trợ lý AI/}).click();
  await page.waitForFunction(()=>{const input=document.querySelector('textarea[placeholder="Nhập câu hỏi của bạn…"]');return input&&!input.disabled},null,{timeout:20000});
  const source=await context.request.get(new URL('/customer-portal/finance/payment-vouchers',base).href,{headers:{Accept:'application/json'}});assert.equal(source.status(),200);
  const response=await ask(page,`Xem chi tiết phiếu ${own.voucher_code}.`);
  const text=JSON.stringify(response.cards);assert(text.includes(own.voucher_code));
  for(const value of [own.total_vnd,own.paid_vnd,own.remaining_vnd])assert(text.includes(Number(value).toLocaleString('vi-VN')+' ₫'));
  const cross=await ask(page,`Xem chi tiết phiếu ${other.voucher_code}.`);
  assert(!JSON.stringify(cross.cards).includes(other.voucher_code));assert(!JSON.stringify(cross.cards).includes(Number(other.total_vnd).toLocaleString('vi-VN')+' ₫'));
  const visible=await page.getByRole('article',{name:'Trợ lý AI',exact:true}).last().innerText();
  assert(visible.includes(cross.cards[0].title));assert(!visible.includes(other.voucher_code));
  evidence.push({account:side,own:{correlation_id:response.correlation_id,cards:response.cards},cross:{correlation_id:cross.correlation_id,cards:cross.cards},backendStatus:source.status()});
  if(process.env.CHATBOT_QA_EVIDENCE)await page.screenshot({path:process.env.CHATBOT_QA_EVIDENCE+`-${side}.png`});
  await context.close();
 }
}finally{await browser.close();if(process.env.CHATBOT_QA_EVIDENCE)await writeFile(process.env.CHATBOT_QA_EVIDENCE+'.json',JSON.stringify(evidence,null,2));}
console.log('PASS: real mobile UI, voucher codes, backend money, ownership A/B');
