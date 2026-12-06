import { Input } from "../ui/input";
import { rentalMax, type RentalUnit } from "../../lib/rentalDuration";

interface Props {
  value: string;
  unit: RentalUnit;
  onChange: (next: { value: string; unit: RentalUnit }) => void;
  disabled?: boolean;
  id?: string;
}

/** A number with a "zile / ore" choice next to it, for how long a rental lasts. */
export function RentalDurationInput({ value, unit, onChange, disabled, id }: Props) {
  return (
    <div className="flex">
      <Input
        id={id}
        type="number"
        min={1}
        max={rentalMax(unit)}
        disabled={disabled}
        value={disabled ? "" : value}
        placeholder={disabled ? "—" : ""}
        className="min-w-0 rounded-r-none"
        onChange={(event) => onChange({ value: event.target.value, unit })}
      />
      <select
        aria-label="Unitatea duratei"
        disabled={disabled}
        value={unit}
        onChange={(event) => onChange({ value, unit: event.target.value as RentalUnit })}
        className="h-10 shrink-0 rounded-r-md border border-l-0 border-input bg-muted/40 px-2 text-sm text-foreground focus:outline-none focus:ring-2 focus:ring-ring disabled:cursor-not-allowed disabled:opacity-50"
      >
        <option value="days">zile</option>
        <option value="hours">ore</option>
      </select>
    </div>
  );
}
