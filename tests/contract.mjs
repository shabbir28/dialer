import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import SwaggerParser from "@apidevtools/swagger-parser";
import Ajv2020 from "ajv/dist/2020.js";
import addFormats from "ajv-formats";

export const canonicalFile = new URL("../backend/resources/openapi/v1.json", import.meta.url);

export async function readContract(file = canonicalFile) {
  const raw = JSON.parse(await readFile(file, "utf8"));
  const resolved = await SwaggerParser.validate(structuredClone(raw), {
    resolve: { external: false },
  });
  return { raw, resolved };
}

const ajv = new Ajv2020({ allErrors: true });
addFormats(ajv);
// Form layout and scoped lookup annotations carry no JSON validation semantics.
for (const keyword of ["x-section", "x-reference"]) ajv.addKeyword({keyword, valid:true});
ajv.addFormat("iana-timezone", value => {
  try { new Intl.DateTimeFormat("en", {timeZone:value}); return true; }
  catch { return false; }
});

/** Diagnostic paths come only from the contract. Never echo instance data or validator parameters. */
export function schemaViolation(schema, value) {
  const validate = ajv.compile(schema);
  if (validate(value)) return null;
  return validate.errors?.[0]?.schemaPath ?? "schema mismatch";
}

export function assertValid(schema, value, context) {
  const validate = ajv.compile(schema);
  assert.ok(validate(value), `${context}: ${ajv.errorsText(validate.errors)}`);
}
