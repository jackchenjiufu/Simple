import { defineConfig } from 'vite';
import uni from '@dcloudio/vite-plugin-uni';
// H5 部署路径是 /doo/h5/（线上由 nginx 反代该目录），base 必须与之一致，否则 assets 404
export default defineConfig({
  base: '/doo/h5/',
  plugins: [uni()]
});
