import base from "./inspection.vitest.config.mjs";
export default { ...base, test: { ...base.test,
  deps: { optimizer: { client: { enabled: true, include: ["antd", "@ant-design/icons", "@testing-library/react"] } } },
  include: ["tests/partnerCostDispatch.test.tsx", "tests/batchDetailModal.test.tsx"] } };
