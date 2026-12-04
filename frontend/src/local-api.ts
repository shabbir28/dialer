type ProbeName = "health" | "ready";

type ProbeReply = {
  status: number;
  body: { meta: { request_id: string } };
};

type ProbeProblem = {
  problem: string;
  status?: number;
  requestId?: string;
};

export type ProbeResult = ProbeReply | ProbeProblem;
export type LocalSnapshot = { health: ProbeResult; readiness: ProbeResult };

const loopbackHosts = new Set(["127.0.0.1", "localhost", "[::1]"]);
const uuid = /^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/i;

function exactKeys(value: unknown, ...keys: string[]): value is Record<string, unknown> {
  return value !== null && typeof value === "object" && !Array.isArray(value)
    && Object.keys(value).length === keys.length
    && keys.every((key) => Object.hasOwn(value, key));
}

function matchesProbe(body: unknown, name: ProbeName, status: number, id: string): body is ProbeReply["body"] {
  if (status === 200 && exactKeys(body, "data", "meta") && exactKeys(body.meta, "request_id") && body.meta.request_id === id) {
    if (name === "health") return exactKeys(body.data, "status") && body.data.status === "ok";
    return exactKeys(body.data, "status", "checks") && body.data.status === "ready"
      && exactKeys(body.data.checks, "postgresql", "redis")
      && body.data.checks.postgresql === "up" && body.data.checks.redis === "up";
  }
  const code = status === 500 ? "internal_error" : name === "ready" && status === 503 ? "service_unavailable" : undefined;
  return code !== undefined && exactKeys(body, "error", "meta") && exactKeys(body.meta, "request_id")
    && body.meta.request_id === id && exactKeys(body.error, "code", "message")
    && body.error.code === code && typeof body.error.message === "string" && body.error.message.length > 0;
}

async function requestProbe(name: ProbeName, signal: AbortSignal): Promise<ProbeResult> {
  try {
    const response = await fetch(`/api/v1/${name}`, {
      headers: { Accept: "application/json" },
      credentials: "omit", cache: "no-store", mode: "same-origin", redirect: "error", signal,
    });
    const header = response.headers.get("X-Request-ID");
    const id = header && uuid.test(header) ? header : undefined;
    const invalid: ProbeProblem = {
      problem: "The response did not match the M01 API contract.",
      status: response.status,
      requestId: id,
    };
    if (!id || !/^application\/json(?:\s*;|$)/i.test(response.headers.get("Content-Type") ?? "")) return invalid;
    const body: unknown = await response.json().catch(() => null);
    return matchesProbe(body, name, response.status, id) ? { status: response.status, body } : invalid;
  } catch {
    return { problem: signal.aborted ? "The request was interrupted or timed out." : "The local API could not be reached." };
  }
}

export async function loadLocalProbes(signal: AbortSignal): Promise<LocalSnapshot> {
  if (!loopbackHosts.has(globalThis.location?.hostname)) {
    const problem = "Open the console on a loopback address to use the local API.";
    return { health: { problem }, readiness: { problem } };
  }
  const bounded = AbortSignal.any([signal, AbortSignal.timeout(10_000)]);
  const [health, readiness] = await Promise.all([requestProbe("health", bounded), requestProbe("ready", bounded)]);
  return { health, readiness };
}
