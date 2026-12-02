import base from './inspection.vitest.config.mjs';
export default { ...base, test: { ...base.test, pool: 'threads', testTimeout: 30000, include: ['tests/sepayReconciliation.test.tsx'],
  deps: { optimizer: { client: { enabled: true, include: ['antd', '@ant-design/icons', '@testing-library/react'] } } } } };
