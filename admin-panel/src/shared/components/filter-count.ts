import type { CrudFilters } from "@refinedev/core";

function isApplied(value: unknown): boolean {
  if (typeof value === "string") return value.trim() !== "";
  if (Array.isArray(value)) return value.some(isApplied);
  return value !== null && value !== undefined;
}

export function countAppliedFilters(...values: unknown[]): number {
  return values.filter(isApplied).length;
}

export function countAppliedTableFilters(filters: CrudFilters, dateFields: readonly string[]): number {
  return new Set(filters.flatMap((filter) => {
    if ("field" in filter && isApplied(filter.value)) {
      return [dateFields.includes(filter.field) ? "dateRange" : filter.field];
    }
    return [];
  })).size;
}
