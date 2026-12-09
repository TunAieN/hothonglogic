import { mergeConfig } from 'vite';
import base from '../vite.config.js';
export default mergeConfig(base, { server: { host: '127.0.0.1', port: 5175, strictPort: true,
  proxy: Object.fromEntries(['/customer-auth', '/customer-portal', '/sanctum'].map(path => [path, 'http://127.0.0.1:8012'])) } });
