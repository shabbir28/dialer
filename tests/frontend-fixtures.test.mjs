import assert from "node:assert/strict";
import test from "node:test";
import { readFoundation, scenarios } from "../frontend/src/foundation.ts";
import { loadLocalProbes } from "../frontend/src/local-api.ts";
import { assertValid, readContract } from "./contract.mjs";

const { resolved } = await readContract();

for (const { id } of scenarios) {
  test(`frontend fixture conforms to OpenAPI: ${id}`, () => {
    const { health, readiness } = readFoundation(id);
    for (const [path, response] of [
      ["/api/v1/health", health],
      ["/api/v1/ready", readiness],
    ]) {
      const schema = resolved.paths[path].get.responses[response.status];
      assert.ok(schema, `Undocumented status ${response.status} for ${path}`);
      assertValid(schema.content["application/json"].schema, response.body, path);
      const header = response.headers["X-Request-ID"];
      assertValid(schema.headers["X-Request-ID"].schema, header, path);
      assert.equal(header, response.body.meta.request_id);
    }
  });
}

test("the local probe reader accepts the documented success, dependency and error responses", async (t) => {
  const location = Object.getOwnPropertyDescriptor(globalThis, "location");
  Object.defineProperty(globalThis, "location", { configurable: true, value: { hostname: "127.0.0.1" } });
  t.after(() => {
    if (location) Object.defineProperty(globalThis, "location", location);
    else delete globalThis.location;
  });

  const statusByPath = { "/api/v1/health": 200, "/api/v1/ready": 200 };
  function example(path) {
    const status = statusByPath[path];
    return resolved.paths[path].get.responses[status].content["application/json"].example;
  }
  t.mock.method(globalThis, "fetch", async (path) => {
    const body = example(path);
    return Response.json(body, { status: statusByPath[path], headers: { "X-Request-ID": body.meta.request_id } });
  });
  for (const [healthStatus, readyStatus] of [[200, 200], [200, 503], [500, 500]]) {
    statusByPath["/api/v1/health"] = healthStatus;
    statusByPath["/api/v1/ready"] = readyStatus;
    const { health, readiness } = await loadLocalProbes(new AbortController().signal);
    assert.equal(health.status, healthStatus);
    assert.equal(readiness.status, readyStatus);
    assert.deepEqual(health.body, example("/api/v1/health"));
    assert.deepEqual(readiness.body, example("/api/v1/ready"));
  }
});
