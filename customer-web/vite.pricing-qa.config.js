import original from "./vite.config.js";
export default { ...original, server: { ...original.server, host:"127.0.0.1", port:5183, strictPort:true,
  proxy:{ "/customer-portal/public-pricing":"http://127.0.0.1:8011", ...original.server.proxy, "/sanctum":"http://127.0.0.1:8011" },
} };
