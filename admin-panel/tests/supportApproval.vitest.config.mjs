import base from './supportSuperAdmin.vitest.config.mjs';
export default {...base,test:{...base.test,include:[...base.test.include,'tests/supportApproval.test.tsx']}};
