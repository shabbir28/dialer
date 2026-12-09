import { addKeyOperations } from './compose-key-operations.mjs';
import assert from "node:assert/strict";
import { readFile, readdir, writeFile } from "node:fs/promises";
import { pathToFileURL } from "node:url";

const root = new URL("../backend/resources/openapi/", import.meta.url);
const modules = new URL("modules/", root);
const published = new URL("v1.json", root);

function mergeUnique(target, entries, label) {
  for (const [key, value] of Object.entries(entries)) {
    assert.ok(!Object.hasOwn(target, key), `Duplicate ${label}: ${key}`);
    target[key] = value;
  }
}

export async function compose() {
  const document = JSON.parse(await readFile(new URL("foundation.json", root), "utf8"));
  const files = (await readdir(modules)).filter(name => name.endsWith(".json")).sort();
  for (const name of files) {
    const part = JSON.parse(await readFile(new URL(name, modules), "utf8"));
    assert.ok(Object.hasOwn(part, "paths"), `Missing paths: ${name}`);
    // Public bootstrap endpoints and bearer-token endpoints declare their own scheme.
    // Scoped application modules use the same first-party session by default.
    for (const item of Object.values(part.paths)) {
      for (const method of ["get", "post", "put", "patch", "delete"]) {
        const operation = item[method];
        if (!operation) continue;
        const parameters = [...(item.parameters ?? []), ...(operation.parameters ?? [])];
        const identifiers = parameters.filter(parameter => parameter.in === "path" && parameter.schema?.type === "integer");
        for (const identifier of identifiers) identifier.schema.format ??= "int64";
        if (identifiers.length) operation.responses["404"] ??= { $ref: "#/components/responses/WorkspaceError404" };
        operation.security ??= [{ WorkspaceSession: [] }];
        if (method === "get" || !operation.security.some(scheme => Object.hasOwn(scheme, "WorkspaceSession"))) continue;
        if (!parameters.some(p => p.in === "header" && p.name.toLowerCase() === "x-xsrf-token" || p.$ref === "#/components/parameters/WorkspaceXsrfToken")) {
          operation.parameters ??= [];
          operation.parameters.push({ $ref: "#/components/parameters/WorkspaceXsrfToken" });
        }
      }
    }
    mergeUnique(document.paths, part.paths, "path");
    for (const [kind, entries] of Object.entries(part.components ?? {})) {
      document.components[kind] ??= {};
      mergeUnique(document.components[kind], entries, kind);
    }
  }
  addKeyOperations(document);
  for (const [path, item] of Object.entries(document.paths)) {
    if (['/api/v1/health', '/api/v1/ready'].includes(path)) continue;
    for (const method of ['get', 'post', 'put', 'patch', 'delete']) {
      if (item[method]) item[method].responses['403'] ??= { $ref: '#/components/responses/WorkspaceError403' };
    }
  }
  return document;
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const document = await compose();
  if (process.argv.includes("--write")) {
    await writeFile(published, JSON.stringify(document, null, 2) + "\n");
  } else {
    assert.deepEqual(JSON.parse(await readFile(published, "utf8")), document, "Regenerate the OpenAPI artifact using --write");
  }
  console.log(`OpenAPI composition verified for ${Object.keys(document.paths).length} paths.`);
}
