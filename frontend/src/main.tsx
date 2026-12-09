import { StrictMode } from "react";
import { createRoot } from "react-dom/client";
import App from "./App";
import { MantineRoot } from "./MantineRoot";
import { reloadForNewBuild } from "./ReloadOnStaleBuild";

// Vite reports a missing hashed file (a deploy replaced it) before the router sees the error.
window.addEventListener("vite:preloadError", (event) => { if (reloadForNewBuild()) event.preventDefault(); });

const root = document.getElementById("root");
if (!root) throw new Error("The application root is missing.");

createRoot(root).render(
  <StrictMode>
    <MantineRoot>
      <App />
    </MantineRoot>
  </StrictMode>,
);
