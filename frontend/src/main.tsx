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

// Start fetching the admin pages right away, in parallel with the sign-in check, so the page chunk is usually there
// by the time the session answers (one loader instead of a second wait). The rest follows when the browser is idle.
void import("./workspace-pages");
const warmUp = () => { void import("./Overview"); };
if (typeof window.requestIdleCallback === "function") window.requestIdleCallback(warmUp, { timeout: 1500 });
else globalThis.setTimeout(warmUp, 800);
