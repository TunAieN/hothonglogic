import base from "./inspection.vitest.config.mjs";
export default { ...base, test: { ...base.test, include: ["tests/batchWorkspacePresentation.test.tsx"] } };
