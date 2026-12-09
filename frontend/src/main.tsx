import { StrictMode } from "react";
import { createRoot } from "react-dom/client";
import App from "./App";
import { MantineRoot } from "./MantineRoot";

const root = document.getElementById("root");
if (!root) throw new Error("The application root is missing.");

createRoot(root).render(
  <StrictMode>
    <MantineRoot>
      <App />
    </MantineRoot>
  </StrictMode>,
);
