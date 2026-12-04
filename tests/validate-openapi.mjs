import assert from "node:assert/strict";
import { readContract, assertValid } from "./contract.mjs";
import { compose } from "./compose-openapi.mjs";

const { raw, resolved } = await readContract(process.argv[2]);
assert.deepEqual(raw, await compose(), "The published contract must match the module fragments");
if (process.argv[2]) {
  const canonical = await readContract();
  assert.deepEqual(raw, canonical.raw, "Export differs from the canonical document");
}

let checked = 0;
for (const [name, response] of Object.entries(resolved.components.responses)) {
  const media = response.content["application/json"];
  assert.ok(Object.hasOwn(media, "example"), `Missing example for ${name}`);
  assertValid(media.schema, media.example, name);
  checked++;
}

for (const [path, item] of Object.entries(resolved.paths)) {
  for (const method of ["get", "post", "put", "patch", "delete"]) {
    const operation = item[method];
    if (!operation) continue;
    for (const [status, response] of Object.entries(operation.responses)) {
      const header = response.headers?.["X-Request-ID"];
      assert.ok(header?.required, `Missing request ID header for ${method} ${path} ${status}`);
      assert.equal(header.schema.format, "uuid");
    }
  }
}

const documentSchema = resolved.paths["/api/v1/openapi.json"].get.responses["200"].content["application/json"].schema;
assertValid(documentSchema, raw, "OpenAPI response");
console.log(`Validated OpenAPI ${raw.openapi}, ${Object.keys(raw.paths).length} paths, ${checked} response examples and the raw specification response.`);
