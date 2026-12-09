import base from './supportMaster.vitest.config.mjs';
export default { ...base, test: { ...base.test, include: [...base.test.include, 'tests/supportRedesign.test.tsx'] } };
