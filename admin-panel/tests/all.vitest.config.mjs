import base from './inspection.vitest.config.mjs';
export default { ...base, test: { ...base.test, include: ['tests/*.test.ts', 'tests/*.test.tsx'], maxWorkers: 1,
  // These two suites intentionally mock Ant Design; use their unoptimized configs.
  exclude: ['tests/confirmPackageItemsModal.test.tsx', 'tests/batchWorkspacePresentation.test.tsx'],
  deps: { optimizer: { client: { enabled: true, include: ['antd', '@ant-design/icons', '@testing-library/react'] } } },
} };
