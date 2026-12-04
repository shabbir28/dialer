# Custom Dialer workspace

Use Node 24 and the repository lockfile. From the frontend directory run:

```powershell
npm.cmd ci
npm.cmd run dev
```

Open the loopback URL printed by Vite. The root selects the permitted interface after authentication. Open `/lab` for the offline synthetic overview. **System health** opens the M01 console. Choose **Local Laravel API** to compare the public liveness and readiness probes on the local Laravel server at port 8000. Each response displays its request ID. **Sign in** opens the local Sanctum flow. Administrators use the sidebar, operators start at the agent station and auditors start in the supervisor console.

```powershell
npm.cmd test
npm.cmd run build
npm.cmd run test:browser -- --live
npm.cmd run test:identity-browser
npm.cmd run test:monitoring-browser
npm.cmd run test:domains-browser
npm.cmd run test:routes-browser
```

Browser tests use installed Chrome with its sandbox enabled. Run the build first. The identity, domain and monitoring tests require the migrated local PostgreSQL test profile. The route contract checks also use the dependencies installed in the root `tests` project. They verify the dedicated test database before creating or removing a fixture. The monitoring test starts its own ephemeral Reverb on loopback. The HTTP and WebSocket processes terminate when the test finishes.

See the [architecture and verification matrix](../docs/FRONTEND_ARCHITECTURE.md), [UI design system](../docs/UI_DESIGN_SYSTEM.md) and [native Laravel setup](../README.md).
