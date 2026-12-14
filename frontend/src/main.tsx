import { StrictMode } from "react";
import { createRoot } from "react-dom/client";
import App from "./App";
import { MantineRoot } from "./MantineRoot";
import { reloadForNewBuild } from "./ReloadOnStaleBuild";
import { restoreAppMode } from "./app-mode";

restoreAppMode();

// Vite reports a missing hashed file (a deploy replaced it) before the router sees the error.
window.addEventListener("vite:preloadError", (event) => { if (reloadForNewBuild()) event.preventDefault(); });

// Keep the tab icon in sync when an existing development tab reloads its modules.
const favicon = document.querySelector<HTMLLinkElement>('link[rel="icon"]');
if (favicon) {
  favicon.type = 'image/png';
  favicon.sizes.value = '32x32';
  favicon.href = '/branding/dialvora-favicon.png?v=5';
}
const root = document.getElementById("root");
if (!root) throw new Error("The application root is missing.");

createRoot(root).render(
  <StrictMode>
    <MantineRoot>
      <App />
    </MantineRoot>
  </StrictMode>,
);

// Fetch the heavy admin code while the browser is idle, in parallel with the sign-in check, instead of after it.
const warmUp = () => { void import("./workspace-pages"); void import("./Overview"); };
if (typeof window.requestIdleCallback === "function") window.requestIdleCallback(warmUp, { timeout: 1500 });
else globalThis.setTimeout(warmUp, 800);
