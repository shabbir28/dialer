import { defineConfig } from "vite";
import react from "@vitejs/plugin-react";
import tailwind from "@tailwindcss/vite";
import { fileURLToPath } from "node:url";

const labServer = {
  host: "127.0.0.1",
  fs: { allow: [
    fileURLToPath(new URL(".", import.meta.url)),
    fileURLToPath(new URL("../backend/resources/key-permissions.json", import.meta.url)),
    fileURLToPath(new URL("../backend/resources/configuration-catalog.json", import.meta.url)),
  ] },
  proxy: {
    "^/api/v1/": {
      target: "http://127.0.0.1:8000",
      changeOrigin: true,
      followRedirects: false,
    },
  },
};

export default defineConfig({
  plugins: [react(), tailwind()],
  build: {
    rolldownOptions: {
      output: {
        advancedChunks: {
          groups: [
            { name: 'vendor-react', test: /node_modules[\\/](react|react-dom|react-router|react-router-dom|scheduler)[\\/]/ },
            { name: 'vendor-mantine', test: /node_modules[\\/]@mantine[\\/]/ },
            { name: 'vendor-charts', test: /node_modules[\\/](recharts|d3-[a-z-]+|victory-vendor)[\\/]/ },
            { name: 'vendor-query', test: /node_modules[\\/]@tanstack[\\/]/ },
          ],
        },
      },
    },
  },
  server: labServer,
  preview: labServer,
});
