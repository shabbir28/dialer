import assert from "node:assert/strict";
import test from "node:test";
import { readFoundation, scenarios } from "../src/foundation.ts";

test("healthy dependencies produce separate successful liveness and readiness responses", () => {
  const { health, readiness } = readFoundation("ready");
  assert.equal(health.status, 200);
  assert.deepEqual(health.body.data, { status: "ok" });
  assert.equal(readiness.status, 200);
  assert.deepEqual(readiness.body.data, {
    status: "ready",
    checks: { postgresql: "up", redis: "up" },
  });
});

test("each dependency failure preserves liveness and returns the same safe error", () => {
  for (const id of ["postgresql-unavailable", "redis-unavailable"]) {
    const { health, readiness } = readFoundation(id);
    assert.equal(health.status, 200);
    assert.equal(health.body.data.status, "ok");
    assert.equal(readiness.status, 503);
    assert.deepEqual(readiness.body.error, {
      code: "service_unavailable",
      message: "Service Unavailable",
    });
    assert.deepEqual(Object.keys(readiness.body).sort(), ["error", "meta"]);
  }
});

test("replaying offline preserves correlation IDs and returns independent payloads", (t) => {
  const fetch = t.mock.method(globalThis, "fetch", () => {
    throw new Error("A fixture attempted a network request");
  });
  for (const { id } of scenarios) {
    const first = readFoundation(id);
    const replay = readFoundation(id);
    assert.deepEqual(first, replay);
    assert.notEqual(first.readiness.body, replay.readiness.body);
    assert.notEqual(first.health.body.meta.request_id, first.readiness.body.meta.request_id);
    for (const response of Object.values(replay)) {
      assert.equal(response.headers["X-Request-ID"], response.body.meta.request_id);
    }
  }
  assert.equal(fetch.mock.callCount(), 0);
});

test("unknown scenarios are rejected before returning a snapshot", () => {
  assert.throws(() => readFoundation("missing"), RangeError);
});
