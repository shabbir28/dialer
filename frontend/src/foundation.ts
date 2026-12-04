export const scenarios = [
  {
    id: "ready",
    label: "All services ready",
    readinessRequestId: "8199f6c0-a181-40cb-9532-9840a031a853",
  },
  {
    id: "postgresql-unavailable",
    label: "PostgreSQL unavailable",
    readinessRequestId: "bd0b671c-e865-4611-b1ac-e64125afa232",
  },
  {
    id: "redis-unavailable",
    label: "Redis unavailable",
    readinessRequestId: "532616cf-8cbd-45ee-b3ad-14b09352cc50",
  },
] as const;

export type ScenarioId = (typeof scenarios)[number]["id"];

type ProbeResponse<Status extends 200 | 503, Payload> = {
  status: Status;
  headers: { "X-Request-ID": string };
  body: Payload & { meta: { request_id: string } };
};

type Health = ProbeResponse<200, { data: { status: "ok" } }>;
type Ready = ProbeResponse<200, {
  data: { status: "ready"; checks: { postgresql: "up"; redis: "up" } };
}>;
type Unavailable = ProbeResponse<503, {
  error: { code: "service_unavailable"; message: string };
}>;

export interface FoundationSnapshot {
  health: Health;
  readiness: Ready | Unavailable;
}

function response<const Status extends 200 | 503, const Payload>(
  status: Status,
  requestId: string,
  payload: Payload,
): ProbeResponse<Status, Payload> {
  return {
    status,
    headers: { "X-Request-ID": requestId },
    body: { ...payload, meta: { request_id: requestId } },
  };
}

export function readFoundation(id: ScenarioId): FoundationSnapshot {
  const scenario = scenarios.find((item) => item.id === id);
  if (!scenario) throw new RangeError("Unknown foundation scenario");

  const health = response(200, "bc773e9c-1c23-40cd-adff-da956d24ab1a", {
    data: { status: "ok" },
  });
  const readiness = scenario.id === "ready"
    ? response(200, scenario.readinessRequestId, {
        data: { status: "ready", checks: { postgresql: "up", redis: "up" } },
      })
    : response(503, scenario.readinessRequestId, {
        error: { code: "service_unavailable", message: "Service Unavailable" },
      });

  return { health, readiness };
}
