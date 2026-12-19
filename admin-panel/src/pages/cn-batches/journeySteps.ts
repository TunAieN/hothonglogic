type TimelineEvent = {
  status: string;
  effective_at?: string | null;
  occurred_at?: string | null;
  time_source?: "event" | "recorded";
};

type TimelineBatch = {
  status: string;
  journeyStatus?: string | null;
  departedAt?: string | null;
  arrivedAt?: string | null;
};

type TimelineJourney = {
  status: string;
  journey_status?: string | null;
  events: TimelineEvent[];
};

export const milestones = ["departed", "international_in_transit", "import_customs_processing", "import_customs_cleared", "arrived_vn"] as const;

const groupByStatus: Record<string, number> = {
  departed: 0,
  export_customs_processing: 1,
  export_customs_cleared: 1,
  international_in_transit: 1,
  import_customs_processing: 2,
  import_customs_cleared: 3,
  vn_warehouse_in_transit: 3,
  arrived_vn: 4,
};

const eventTimestamp = (event?: TimelineEvent) => event?.effective_at ?? event?.occurred_at;

export function currentJourneyStatus(batch: TimelineBatch, data?: TimelineJourney) {
  const physical = data?.status ?? batch.status;
  if (physical === "arrived_vn" || physical === "completed") return "arrived_vn";
  if (physical !== "exporting") return undefined;

  const current = data ? data.journey_status : batch.journeyStatus;
  if (current === "vn_warehouse_in_transit" && !data?.events.some(event => event.status === "import_customs_cleared" && eventTimestamp(event))) {
    const lastSupported = [...(data?.events ?? [])]
      .filter(event => groupByStatus[event.status] < 3 && eventTimestamp(event))
      .sort((a, b) => groupByStatus[b.status] - groupByStatus[a.status])[0];
    return lastSupported?.status ?? (batch.departedAt ? "departed" : undefined);
  }
  return current ?? (batch.departedAt ? "departed" : undefined);
}

export function journeySteps(batch: TimelineBatch, data?: TimelineJourney) {
  const events = new Map<string, TimelineEvent>();
  for (const event of data?.events ?? []) {
    if (!events.has(event.status) && eventTimestamp(event)) events.set(event.status, event);
  }
  const current = currentJourneyStatus(batch, data);
  const currentGroup = current === undefined ? -1 : groupByStatus[current] ?? -1;
  const physical = data?.status ?? batch.status;

  return milestones.map((key, index) => {
    const selected = index === currentGroup;
    const status = selected && current ? current : key;
    const event = events.get(status);
    const arrivalTime = physical === "arrived_vn" || physical === "completed" ? batch.arrivedAt : undefined;
    const time = eventTimestamp(event) ?? (key === "departed" ? batch.departedAt : key === "arrived_vn" ? arrivalTime : undefined);
    const completed = !selected && Boolean(time) && (currentGroup < 0 || index < currentGroup);
    return { key, status, selected, completed, time, recordedTime: event?.time_source === "recorded" };
  });
}
