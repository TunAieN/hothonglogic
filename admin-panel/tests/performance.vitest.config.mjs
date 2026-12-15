import base from './inspection.vitest.config.mjs';
export default { ...base, test: { ...base.test, include: ['tests/performance*.test.ts', 'tests/performance*.test.tsx'], maxWorkers: 1,
  deps: { optimizer: { client: { enabled: true, include: ['antd', '@ant-design/icons', '@testing-library/react'] } } },
} };
