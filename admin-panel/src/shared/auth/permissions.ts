import type { User } from "../types";

export const hasPermission = (
  user: User | null | undefined,
  permission: string,
): boolean => {
  if (!user || (user.status && user.status !== "active")) {
    return false;
  }

  const permissions = user.role?.permissions ?? [];
  if (user.role?.key === "china_warehouse_partner") {
    return ["cn_batches.read", "cn_batches.create", "cn_batches.update", "cn_batches.dispatch"].includes(permission)
      && permissions.includes(permission);
  }

  return permissions.includes("all") || permissions.includes(permission);
};
