// Reuse the workspace's installed test runtime without changing app dependencies.
import { fileURLToPath } from "node:url";
const path = (relative) => fileURLToPath(new URL(relative, import.meta.url));
export default {
  root: path("../"),
  resolve: { alias: {
    react: path("../../customer-web/node_modules/react"),
    "react-dom": path("../../customer-web/node_modules/react-dom"),
    vitest: path("../../customer-web/node_modules/vitest"),
    "@testing-library/react": path("../../customer-web/node_modules/@testing-library/react"),
  } },
  test: { environment: "jsdom", include: ["tests/confirmPackageItemsModal.test.tsx"], testTimeout: 15000,
    server: { deps: { inline: true } },
  },
};
