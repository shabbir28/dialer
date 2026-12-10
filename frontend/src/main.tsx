import { StrictMode } from "react";
import { createRoot } from "react-dom/client";
import App from "./App";
import { MantineRoot } from "./MantineRoot";

// Keep the tab icon in sync when an existing development tab reloads its modules.
const favicon = document.querySelector<HTMLLinkElement>('link[rel="icon"]');
if (favicon) {
  favicon.type = 'image/svg+xml';
  favicon.sizes.value = 'any';
  favicon.href = '/favicon-dv.svg?v=4';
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
