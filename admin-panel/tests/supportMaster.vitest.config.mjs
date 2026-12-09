import base from './supportCenter.vitest.config.mjs';
export default {...base,test:{...base.test,include:['tests/supportCenter.test.tsx','tests/supportMaster.test.tsx']}};
