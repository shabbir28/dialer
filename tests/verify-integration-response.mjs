import { createInterface } from "node:readline";
import { readContract, schemaViolation } from "./contract.mjs";

const { resolved } = await readContract();

function validate({ method, path, status, contentType, requestId, content }) {
  const definition = resolved.paths[path]?.[method.toLowerCase()]?.responses?.[String(status)];
  if (!definition) return "undocumented operation/status";
  const mediaType = contentType.split(";", 1)[0].trim().toLowerCase();
  const schema = definition.content?.[mediaType]?.schema;
  if (!schema) return "undocumented response media type";
  const header = definition.headers?.["X-Request-ID"]?.schema;
  if (!header || schemaViolation(header, requestId)) return "invalid X-Request-ID header";
  const body = JSON.parse(content);
  if (path !== "/api/v1/openapi.json" && body?.meta?.request_id !== requestId) {
    return "correlation ID differs from response metadata";
  }
  return schemaViolation(schema, body);
}

for await (const line of createInterface({ input: process.stdin, crlfDelay: Infinity })) {
  try {
    process.stdout.write((validate(JSON.parse(line)) ?? "ok") + "\n");
  } catch {
    // Actual error messages can contain private input. Only this fixed diagnostic crosses the pipe.
    process.stdout.write("invalid JSON response or schema\n");
  }
}
