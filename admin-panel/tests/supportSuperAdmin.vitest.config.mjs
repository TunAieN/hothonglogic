import base from './supportRedesign.vitest.config.mjs';
export default { ...base, test: { ...base.test, include: [...base.test.include, 'tests/supportSuperAdmin.test.tsx'] } };
