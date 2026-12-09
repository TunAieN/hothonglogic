import base from './purchaseOwnership.vitest.config.mjs';
export default {...base,test:{...base.test,include:[...base.test.include,'tests/purchaseIntakeSummary.test.tsx']}};
