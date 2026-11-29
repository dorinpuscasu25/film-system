import { Input } from "./ui/input";

/** The titular's VAT status as the recovery schema uses it; "" = not filled in (never presumed). */
export type VatStatus = "payer" | "non_payer" | "not_applicable" | "";

export const VAT_STATUS_LABELS: Record<string, string> = {
  payer: "Plătitor TVA",
  non_payer: "Neplătitor TVA",
  not_applicable: "Neaplicabil (persoană fizică)",
};

export function vatStatusLabel(status: string | null | undefined, deductible?: boolean | null): string {
  if (!status) return "Statut TVA necompletat";
  if (status === "payer") {
    return deductible == null ? "Plătitor TVA · deductibilitate necompletată" : `Plătitor TVA · ${deductible ? "deductibilă" : "nedeductibilă"} pentru Filmoteca`;
  }
  return VAT_STATUS_LABELS[status] ?? status;
}

export const RESIDENCY_OPTIONS: Array<{ code: string; label: string }> = [
  { code: "MD", label: "Republica Moldova (rezident)" },
  { code: "RO", label: "România" },
  { code: "UA", label: "Ucraina" },
  { code: "US", label: "SUA" },
  { code: "FR", label: "Franța" },
  { code: "DE", label: "Germania" },
  { code: "IT", label: "Italia" },
  { code: "GB", label: "Marea Britanie" },
];

export type FiscalStatusValue = {
  person_type: "PF" | "PJ" | "";
  tax_residency: string;
  vat_status: VatStatus;
  vat_deductible: "" | "1" | "0";
  vat_rate: string;
};

/** Payload fields for the API: empty → null, so nothing is presumed. */
export function fiscalStatusPayload(value: FiscalStatusValue, rateKey = "vat_rate") {
  const payer = value.vat_status === "payer";
  return {
    person_type: value.person_type || null,
    tax_residency: (value.tax_residency || "MD").toUpperCase(),
    vat_status: value.vat_status || null,
    vat_deductible: payer && value.vat_deductible !== "" ? value.vat_deductible === "1" : null,
    [rateKey]: payer && value.vat_rate !== "" ? Number(value.vat_rate) : null,
  };
}

export function fiscalStatusValue(source: {
  person_type?: string | null; tax_residency?: string | null; vat_status?: string | null;
  vat_deductible?: boolean | null; vat_rate?: number | null;
} | null | undefined): FiscalStatusValue {
  return {
    person_type: (source?.person_type as "PF" | "PJ" | undefined) ?? "",
    tax_residency: source?.tax_residency ?? "MD",
    vat_status: (source?.vat_status as VatStatus | undefined) ?? "",
    vat_deductible: source?.vat_deductible == null ? "" : source.vat_deductible ? "1" : "0",
    vat_rate: source?.vat_status === "payer" && source?.vat_rate ? String(source.vat_rate) : "",
  };
}

const selectClass = "flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm text-foreground shadow-sm focus:outline-none focus:ring-2 focus:ring-ring";

function Row({ label, hint, error, children }: { label: string; hint?: string; error?: string; children: React.ReactNode }) {
  return <label className="block space-y-1.5">
    <span className="text-xs font-medium text-muted-foreground">{label}</span>
    {children}
    {error ? <span className="block text-xs text-destructive">{error}</span> : hint ? <span className="block text-[11px] leading-4 text-muted-foreground">{hint}</span> : null}
  </label>;
}

/**
 * Person type, tax residency, VAT status, deductibility and the invoice VAT rate (spec §4).
 * Every field starts empty: the admin states the status, the system never guesses it.
 */
export function FiscalStatusFields({ value, onChange, errors = {}, showPersonType = true }: {
  value: FiscalStatusValue;
  onChange: (value: FiscalStatusValue) => void;
  errors?: Record<string, string | undefined>;
  showPersonType?: boolean;
}) {
  const set = (patch: Partial<FiscalStatusValue>) => onChange({ ...value, ...patch });
  const payer = value.vat_status === "payer";
  const knownResidency = RESIDENCY_OPTIONS.some((option) => option.code === value.tax_residency);
  return <div className="grid gap-4 sm:grid-cols-2">
    {showPersonType ? <Row label="Tip persoană" error={errors.person_type}>
      <select className={selectClass} value={value.person_type} onChange={(e) => {
        const person = e.target.value as FiscalStatusValue["person_type"];
        // "Neaplicabil" is for persons only; a company switching drops it back to "not filled in".
        set({ person_type: person, vat_status: person === "PJ" && value.vat_status === "not_applicable" ? "" : value.vat_status });
      }}>
        <option value="">— alege —</option>
        <option value="PJ">Persoană juridică (PJ)</option>
        <option value="PF">Persoană fizică (PF)</option>
      </select>
    </Row> : null}
    <Row label="Rezidență fiscală" error={errors.tax_residency} hint={value.tax_residency !== "MD" ? "Nerezident: calculul se blochează până când contabilitatea validează regimul fiscal." : undefined}>
      <select className={selectClass} value={knownResidency ? value.tax_residency : "__other"} onChange={(e) => set({ tax_residency: e.target.value === "__other" ? "" : e.target.value })}>
        {RESIDENCY_OPTIONS.map((option) => <option key={option.code} value={option.code}>{option.label}</option>)}
        <option value="__other">Altă țară…</option>
      </select>
      {!knownResidency ? <Input className="mt-2" maxLength={2} placeholder="Cod țară (ISO, 2 litere)" value={value.tax_residency} onChange={(e) => set({ tax_residency: e.target.value.toUpperCase() })} /> : null}
    </Row>
    <Row label="Statut TVA" error={errors.vat_status} hint={value.vat_status === "" ? "Necompletat: vânzările titularului nu se calculează și nu se plătesc până la completare." : undefined}>
      <select className={selectClass} value={value.vat_status} onChange={(e) => {
        const status = e.target.value as VatStatus;
        set({ vat_status: status, ...(status !== "payer" ? { vat_deductible: "", vat_rate: "" } : {}) });
      }}>
        <option value="">— necompletat —</option>
        <option value="payer">Plătitor TVA</option>
        <option value="non_payer">Neplătitor TVA</option>
        {value.person_type !== "PJ" ? <option value="not_applicable">Neaplicabil (persoană fizică)</option> : null}
      </select>
    </Row>
    {payer ? <>
      <Row label="TVA din factura titularului e deductibilă pentru Filmoteca?" error={errors.vat_deductible} hint="DA → TVA de la vânzare nu se scade înainte de împărțire (scenariul 1 / 4).">
        <select className={selectClass} value={value.vat_deductible} onChange={(e) => set({ vat_deductible: e.target.value as FiscalStatusValue["vat_deductible"] })}>
          <option value="">— alege —</option>
          <option value="1">DA</option>
          <option value="0">NU</option>
        </select>
      </Row>
      <Row label="Cota TVA din factura titularului (%)" error={errors.vat_rate}>
        <Input type="number" min="0.01" max="100" step="0.01" placeholder="ex. 20" value={value.vat_rate} onChange={(e) => set({ vat_rate: e.target.value })} />
      </Row>
    </> : null}
  </div>;
}
