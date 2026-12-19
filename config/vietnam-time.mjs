export const BUSINESS_TIME_ZONE = "Asia/Ho_Chi_Minh";

const instantFormat = new Intl.DateTimeFormat("en-GB", {
  timeZone: BUSINESS_TIME_ZONE, day: "2-digit", month: "2-digit", year: "numeric",
  hour: "2-digit", minute: "2-digit", hourCycle: "h23",
});

const calendarPattern = /^([0-9]{4})-([0-9]{2})-([0-9]{2})$/;

export function parseUtcInstant(value) {
  if (typeof value !== "string") return null;
  // An offset-less timestamp from the legacy Laravel/GraphQL serializers represents UTC.
  const timestamp = /^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/i;
  if (!timestamp.test(value)) return null;
  const iso = value.replace(" ", "T");
  const date = new Date(/(?:Z|[+-]\d{2}:?\d{2})$/i.test(iso) ? iso : iso + "Z");
  return Number.isNaN(date.getTime()) ? null : date;
}

export function formatCalendarDate(value, fallback = "—") {
  const parts = typeof value === "string" ? calendarPattern.exec(value) : null;
  return parts ? `${parts[3]}/${parts[2]}/${parts[1]}` : fallback;
}

export function formatVietnamDateTime(value, fallback = "—") {
  if (typeof value === "string" && calendarPattern.test(value)) return formatCalendarDate(value, fallback);
  const instant = parseUtcInstant(value);
  if (!instant) return fallback;
  const { day, month, year, hour, minute } = Object.fromEntries(
    instantFormat.formatToParts(instant).map(({ type, value }) => [type, value]),
  );
  return `${hour}:${minute} ${day}/${month}/${year}`;
}

export function formatVietnamDate(value, fallback = "—") {
  const dateTime = formatVietnamDateTime(value, "");
  return dateTime ? dateTime.slice(-10) : fallback;
}
