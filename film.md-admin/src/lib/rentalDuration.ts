/** A rental lasts some days or some hours (exactly one of the two is set). */
export type RentalUnit = "days" | "hours";

export const MAX_RENTAL_DAYS = 365;
export const MAX_RENTAL_HOURS = 720;

/** "1 zi", "2 zile", "1 oră", "12 ore"; "?" when neither is set. */
export function rentalDurationLabel(days: number | null | undefined, hours?: number | null): string {
  if (hours) {
    return `${hours} ${hours === 1 ? "oră" : "ore"}`;
  }
  if (days) {
    return `${days} ${days === 1 ? "zi" : "zile"}`;
  }
  return "?";
}

/** The unit and number a form shows for a stored rental. */
export function rentalFormValue(days: number | null | undefined, hours?: number | null): { unit: RentalUnit; value: string } {
  if (hours) {
    return { unit: "hours", value: String(hours) };
  }
  return { unit: "days", value: days ? String(days) : "" };
}

/** What the API takes for a form's number and unit. */
export function rentalPayload(unit: RentalUnit, value: string | number): { rental_days: number | null; rental_hours: number | null } {
  const amount = Number(value);
  return unit === "hours"
    ? { rental_days: null, rental_hours: amount }
    : { rental_days: amount, rental_hours: null };
}

export function rentalMax(unit: RentalUnit): number {
  return unit === "hours" ? MAX_RENTAL_HOURS : MAX_RENTAL_DAYS;
}
