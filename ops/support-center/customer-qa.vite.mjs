import { fileURLToPath } from 'node:url';
import base from '../../customer-web/vite.config.js';

// Same-origin QA proxy: preserve the production CORS policy and isolate all customer APIs.
export default {
  ...base,
  root: fileURLToPath(new URL('../../customer-web/', import.meta.url)),
  server: {
    ...base.server,
    host: '127.0.0.1', port: 5191, strictPort: true,
    proxy: {
      '/customer-auth': 'http://127.0.0.1:8025',
      '/customer-portal': 'http://127.0.0.1:8025',
      '/sanctum': 'http://127.0.0.1:8025',
    },
  },
};
