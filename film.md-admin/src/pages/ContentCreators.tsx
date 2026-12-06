import { useEffect, useMemo, useRef, useState, type ReactNode, type RefObject } from "react";
import { useTranslation } from "react-i18next";
import { ArrowLeftIcon, CheckIcon, ChevronRightIcon, ChevronsUpDownIcon, ClockIcon, LinkIcon, MailIcon, PlusIcon, SearchIcon, SendIcon, UnlinkIcon, UserCheckIcon, UserXIcon, XIcon } from "lucide-react";
import { Link } from "react-router-dom";
import { Badge } from "../components/shared/Badge";
import { Modal } from "../components/shared/Modal";
import { Button } from "../components/ui/button";
import { Card, CardContent } from "../components/ui/card";
import { Input } from "../components/ui/input";
import { Label } from "../components/ui/label";
import { Switch } from "../components/ui/switch";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../components/ui/table";
import { adminApi, type ApiRequestError } from "../lib/api";
import type { AdminContent, AdminUser, HolderAccess, HolderAccessResult, RightsHolder } from "../types";
import { FiscalStatusFields, VAT_STATUS_LABELS, fiscalStatusPayload, type VatStatus } from "../components/FiscalStatusFields";

/** How a new titular logs in: invited (account created on acceptance), an existing account, or none. */
type AccessMode = "invite" | "user" | "none";

type HolderForm = {
  user_id: string | number;
  access_mode: AccessMode;
  access_email: string;
  name: string;
  email: string;
  company_name: string;
  person_type: "PF" | "PJ";
  code: string;
  idno: string;
  legal_address: string;
  iban: string;
  bank_name: string;
  bank_swift: string;
  tax_residency: string;
  vat_status: VatStatus;
  vat_deductible: "" | "1" | "0";
  invoice_vat_rate: string;
  vat_code: string;
  contact_person: string;
  phone: string;
  platform_fee_percent: number;
  is_active: boolean;
  content_ids: number[];
};

const EMPTY_FORM: HolderForm = {
  user_id: "",
  access_mode: "invite",
  access_email: "",
  name: "",
  email: "",
  company_name: "",
  person_type: "PJ",
  code: "",
  idno: "",
  legal_address: "",
  iban: "",
  bank_name: "",
  bank_swift: "",
  tax_residency: "MD",
  vat_status: "",
  vat_deductible: "",
  invoice_vat_rate: "",
  vat_code: "",
  contact_person: "",
  phone: "",
  platform_fee_percent: 70,
  is_active: true,
  content_ids: [],
};

/**
 * Titulari: the rights holder of each title (one per title), with the legal and payment
 * details that royalty reports use. VAT status, IDNO and IBAN saved here become the holder's
 * fiscal profile in Raportare, versioned from the day of the change.
 */
export function ContentCreators() {
  const { t } = useTranslation();
  const [items, setItems] = useState<RightsHolder[]>([]);
  const [contentOptions, setContentOptions] = useState<AdminContent[]>([]);
  const [userOptions, setUserOptions] = useState<AdminUser[]>([]);
  const [loading, setLoading] = useState(true);
  const [showForm, setShowForm] = useState(false);
  const [editing, setEditing] = useState<RightsHolder | null>(null);
  const [statementsFor, setStatementsFor] = useState<RightsHolder | null>(null);
  const [statementDetail, setStatementDetail] = useState<Awaited<ReturnType<typeof adminApi.getCreatorStatementDetail>> | null>(null);
  const [loadingStatementId, setLoadingStatementId] = useState<number | null>(null);

  async function openStatement(statementId: number) {
    if (!statementsFor) return;
    setLoadingStatementId(statementId);
    try {
      setStatementDetail(await adminApi.getCreatorStatementDetail(statementsFor.id, statementId));
    } finally {
      setLoadingStatementId(null);
    }
  }
  const [statements, setStatements] = useState<Awaited<ReturnType<typeof adminApi.getCreatorStatements>>["items"]>([]);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [formError, setFormError] = useState<string | null>(null);
  const [form, setForm] = useState<HolderForm>(EMPTY_FORM);
  const [notice, setNotice] = useState<string | null>(null);
  const [contactSource, setContactSource] = useState<"account" | "other">("other");

  async function load() {
    setLoading(true);
    try {
      const [creatorsResponse, contentResponse, usersResponse] = await Promise.all([
        adminApi.getContentCreators(),
        adminApi.getContentIndex(),
        adminApi.getUsers(),
      ]);
      setItems(creatorsResponse.items);
      setContentOptions(contentResponse.items);
      setUserOptions(usersResponse.users);
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => {
    void load();
  }, []);

  function openForm(next: HolderForm, holder: RightsHolder | null) {
    setEditing(holder);
    setForm(next);
    // Already the account's person? Then the contact follows the account.
    const linkedEmail = (holder?.access?.user ?? holder?.user)?.email?.toLowerCase();
    setContactSource(linkedEmail && next.email.trim().toLowerCase() === linkedEmail ? "account" : "other");
    setErrors({});
    setFormError(null);
    setShowForm(true);
  }

  function startCreate() {
    openForm(EMPTY_FORM, null);
  }

  function startEdit(holder: RightsHolder) {
    openForm(
      {
        user_id: holder.user?.id ?? "",
        access_mode: holder.user ? "user" : "none",
        access_email: holder.email ?? "",
        name: holder.name,
        email: holder.email ?? "",
        company_name: holder.company_name ?? "",
        person_type: holder.person_type ?? "PJ",
        code: holder.code ?? "",
        idno: holder.idno ?? "",
        legal_address: holder.legal_address ?? "",
        iban: holder.iban ?? "",
        bank_name: holder.bank_name ?? "",
        bank_swift: holder.bank_swift ?? "",
        tax_residency: holder.tax_residency ?? "MD",
        vat_status: (holder.vat_status ?? "") as VatStatus,
        vat_deductible: holder.vat_deductible == null ? "" : holder.vat_deductible ? "1" : "0",
        invoice_vat_rate: holder.invoice_vat_rate ? String(holder.invoice_vat_rate) : "",
        vat_code: holder.vat_code ?? "",
        contact_person: holder.contact_person ?? "",
        phone: holder.phone ?? "",
        platform_fee_percent: holder.platform_fee_percent,
        is_active: holder.is_active,
        content_ids: holder.contents.map((content) => content.id),
      },
      holder,
    );
  }

  async function submit() {
    setIsSubmitting(true);
    setErrors({});
    setFormError(null);
    // On create the account is chosen in "Cont de acces"; on edit it is managed by the access card.
    const accessPayload: Record<string, unknown> = editing
      ? {}
      : {
          access_mode: form.access_mode,
          access_email: form.access_mode === "invite" ? form.access_email.trim() || form.email.trim() || null : null,
          user_id: form.access_mode === "user" && form.user_id ? Number(form.user_id) : null,
        };
    const payload: Record<string, unknown> = {
      ...accessPayload,
      name: form.name,
      email: form.email || null,
      company_name: form.company_name || null,
      code: form.code.trim() || null,
      idno: form.idno || null,
      legal_address: form.legal_address || null,
      iban: form.iban || null,
      bank_name: form.bank_name || null,
      bank_swift: form.bank_swift || null,
      ...fiscalStatusPayload({
        person_type: form.person_type, tax_residency: form.tax_residency, vat_status: form.vat_status,
        vat_deductible: form.vat_deductible, vat_rate: form.invoice_vat_rate,
      }, "invoice_vat_rate"),
      vat_code: form.vat_status === "payer" ? form.vat_code || null : null,
      contact_person: form.contact_person || null,
      phone: form.phone || null,
      platform_fee_percent: Number(form.platform_fee_percent),
      is_active: form.is_active,
      content_ids: form.content_ids,
    };

    try {
      if (editing) {
        await adminApi.updateContentCreator(editing.id, payload);
        setNotice(`Titularul ${form.name} a fost salvat.`);
      } else {
        const response = await adminApi.createContentCreator(payload);
        setNotice(accessNotice(form.name, response));
      }
      setShowForm(false);
      await load();
    } catch (error) {
      const apiError = error as ApiRequestError;
      setErrors(apiError.errors ?? {});
      setFormError(apiError.message || "Titularul nu a putut fi salvat.");
    } finally {
      setIsSubmitting(false);
    }
  }

  /** An access action from the card (invite, resend, link, unlink) updates the row in place. */
  function applyAccess(holderId: number, result: HolderAccessResult, message: string) {
    const user = result.access.user ? { id: result.access.user.id, name: result.access.user.name, email: result.access.user.email } : null;
    setItems((current) => current.map((item) => (item.id === holderId ? { ...item, access: result.access, user } : item)));
    setEditing((current) => (current && current.id === holderId ? { ...current, access: result.access, user } : current));
    setNotice(message);
    if (result.access_result?.mode === "linked") void adminApi.getUsers().then((response) => setUserOptions(response.users));
  }

  async function remove(id: number) {
    if (!confirm("Confirmă ștergerea? Filmele lui vor rămâne fără titular.")) return;
    await adminApi.deleteContentCreator(id);
    await load();
  }

  async function viewStatements(holder: RightsHolder) {
    setStatementDetail(null);
    setStatementsFor(holder);
    const response = await adminApi.getCreatorStatements(holder.id);
    setStatements(response.items);
  }

  const availableUserOptions = useMemo(() => {
    const currentCreatorUserId = editing?.user?.id ?? null;
    const assignedUserIds = new Set(
      items
        .map((creator) => creator.user?.id)
        .filter((userId): userId is number => Boolean(userId) && userId !== currentCreatorUserId),
    );

    return userOptions.filter((user) => !assignedUserIds.has(user.id));
  }, [editing?.user?.id, items, userOptions]);

  /** Who holds each title now, so picking one held elsewhere says it will move. */
  const holderByContent = useMemo(() => {
    const map = new Map<number, { id: number; name: string }>();
    items.forEach((holder) => holder.contents.forEach((content) => map.set(content.id, { id: holder.id, name: holder.name })));
    return map;
  }, [items]);

  const set = <K extends keyof HolderForm>(key: K, value: HolderForm[K]) => setForm((current) => ({ ...current, [key]: value }));

  /**
   * The person behind the titular's account, to use as contact: the linked user (edit), the user
   * picked or the invited email (create).
   */
  const accountPerson = useMemo(() => {
    const byId = (id: number | null | undefined) => (id ? userOptions.find((user) => user.id === id) ?? null : null);
    if (editing) {
      const linked = editing.access?.user ?? editing.user;
      if (!linked) return null;
      const full = byId(linked.id);
      return { label: linked.email, name: linked.name, email: linked.email, phone: full?.phone ?? null, user: full };
    }
    if (form.access_mode === "user") {
      const user = byId(form.user_id ? Number(form.user_id) : null);
      return user ? { label: user.email, name: user.name, email: user.email, phone: user.phone ?? null, user } : null;
    }
    if (form.access_mode === "invite" && form.access_email.trim()) {
      return { label: form.access_email.trim(), name: "", email: form.access_email.trim(), phone: null, user: null };
    }
    return null;
  }, [editing, form.access_mode, form.access_email, form.user_id, userOptions]);

  /** Fills the contact from the account: name, email, phone; the legal address only when empty. */
  function fillContactFromAccount() {
    if (!accountPerson) return;
    const address = accountPerson.user?.billing_address;
    const addressLine = address ? [address.address_line1, address.address_line2, address.postal_code, address.city].filter(Boolean).join(", ") : "";
    setForm((current) => ({
      ...current,
      contact_person: accountPerson.name || address?.full_name || current.contact_person,
      email: accountPerson.email || current.email,
      phone: accountPerson.phone || current.phone,
      legal_address: current.legal_address || addressLine,
    }));
    setContactSource("account");
  }
  /** Switches to a separate person; fields still holding the account's details are emptied for them. */
  function chooseOtherContact() {
    if (contactSource !== "other" && accountPerson) {
      const same = (a: string, b: string | null | undefined) => Boolean(b) && a.trim().toLowerCase() === (b ?? "").trim().toLowerCase();
      setForm((current) => ({
        ...current,
        contact_person: same(current.contact_person, accountPerson.name) ? "" : current.contact_person,
        email: same(current.email, accountPerson.email) ? "" : current.email,
        phone: same(current.phone, accountPerson.phone) ? "" : current.phone,
      }));
    }
    setContactSource("other");
  }
  const fieldError = (key: string) => errors[key]?.[0];

  return (
    <div className="p-6">
      <div className="mb-4 flex items-center justify-between">
        <div>
          <h1 className="text-2xl font-semibold">{t("creators.title")}</h1>
          <p className="text-sm text-muted-foreground">Fiecare film are un singur titular. Datele fiscale de aici se folosesc în rapoartele de drepturi.</p>
        </div>
        <Button onClick={startCreate}>
          <PlusIcon className="h-4 w-4" />
          {t("creators.create")}
        </Button>
      </div>

      {notice ? (
        <div className="mb-4 flex items-start justify-between gap-4 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
          <p>{notice}</p>
          <button type="button" className="text-xs underline" onClick={() => setNotice(null)}>Închide</button>
        </div>
      ) : null}

      {loading ? (
        <div>{t("common.loading")}</div>
      ) : (
        <Card>
          <CardContent className="p-0">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Titular</TableHead>
                  <TableHead>{t("creators.form.idno")}</TableHead>
                  <TableHead>TVA</TableHead>
                  <TableHead>IBAN</TableHead>
                  <TableHead className="text-right">Filme</TableHead>
                  <TableHead>Cont de acces</TableHead>
                  <TableHead>{t("common.status")}</TableHead>
                  <TableHead className="text-right">{t("common.actions")}</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {items.map((holder) => (
                  <TableRow key={holder.id}>
                    <TableCell>
                      <p className="font-medium">{holder.name}{holder.code ? <span className="ml-2 font-mono text-[11px] font-normal text-muted-foreground">{holder.code}</span> : null}</p>
                      <p className="text-xs text-muted-foreground">
                        {[holder.company_name, holder.person_type, holder.email].filter(Boolean).join(" • ") || "—"}
                      </p>
                    </TableCell>
                    <TableCell className="font-mono text-xs">{holder.idno ?? "—"}</TableCell>
                    <TableCell>
                      <Badge variant={holder.vat_status ? (holder.vat_status === "payer" ? "active" : "inactive") : "suspended"}>
                        {holder.vat_status ? VAT_STATUS_LABELS[holder.vat_status] ?? holder.vat_status : "Necompletat"}
                      </Badge>
                    </TableCell>
                    <TableCell className="font-mono text-xs text-muted-foreground">
                      {holder.iban ? `•••• ${holder.iban.slice(-4)}` : "—"}
                    </TableCell>
                    <TableCell className="text-right">{holder.content_count}</TableCell>
                    <TableCell><AccessSummary access={holder.access} /></TableCell>
                    <TableCell>
                      <Badge variant={holder.is_active ? "active" : "inactive"}>
                        {holder.is_active ? t("common.active") : t("common.inactive")}
                      </Badge>
                    </TableCell>
                    <TableCell>
                      <div className="flex justify-end gap-2">
                        <Button variant="ghost" size="sm" onClick={() => viewStatements(holder)}>
                          {t("creators.statements")}
                        </Button>
                        <Button variant="ghost" size="sm" onClick={() => startEdit(holder)}>
                          {t("common.edit")}
                        </Button>
                        <Button
                          variant="ghost"
                          size="sm"
                          className="text-destructive hover:text-destructive"
                          onClick={() => remove(holder.id)}
                        >
                          {t("common.delete")}
                        </Button>
                      </div>
                    </TableCell>
                  </TableRow>
                ))}
                {items.length === 0 ? (
                  <TableRow>
                    <TableCell colSpan={8} className="py-10 text-center text-sm text-muted-foreground">
                      Niciun titular încă.
                    </TableCell>
                  </TableRow>
                ) : null}
              </TableBody>
            </Table>
          </CardContent>
        </Card>
      )}

      <Modal
        isOpen={showForm}
        onClose={() => setShowForm(false)}
        title={editing ? `${t("common.edit")} — ${editing.name}` : t("creators.create")}
        size="xl"
        footer={
          <>
            <Button variant="outline" onClick={() => setShowForm(false)}>
              {t("common.cancel")}
            </Button>
            <Button onClick={() => void submit()} disabled={isSubmitting || !form.name.trim()}>
              {isSubmitting ? "Se salvează..." : t("common.save")}
            </Button>
          </>
        }
      >
        <div className="space-y-6">
            {formError ? (
              <p className="rounded-lg border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">{formError}</p>
            ) : null}

            <Section title="Identificare">
              <Field
                label="ID titular"
                error={fieldError("code")}
                hint={
                  editing
                    ? "Apare în rapoarte și în ID-urile contractelor (ex. T0609-C001). Șterge-l ca să revii la cel generat."
                    : "Gol = se generează automat (T0001, T0002…). Apare în rapoarte și în ID-urile contractelor."
                }
              >
                <Input
                  value={form.code}
                  onChange={(event) => set("code", event.target.value.toUpperCase().replace(/[^A-Z0-9]/g, ""))}
                  placeholder="T0609"
                  maxLength={16}
                  className="font-mono"
                />
              </Field>
              <div className="hidden md:block" aria-hidden="true" />
              <Field label={t("creators.form.name")} error={fieldError("name")}>
                <Input value={form.name} onChange={(event) => set("name", event.target.value)} placeholder="Kantora Film" />
              </Field>
              <Field label={t("creators.form.company_name")} error={fieldError("company_name")}>
                <Input value={form.company_name} onChange={(event) => set("company_name", event.target.value)} placeholder="Kantora Film SRL" />
              </Field>
              <Field label={t("creators.form.person_type")} error={fieldError("person_type")}>
                <select
                  value={form.person_type}
                  onChange={(event) => set("person_type", event.target.value as HolderForm["person_type"])}
                  className="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                >
                  <option value="PJ">{t("creators.form.person_pj")}</option>
                  <option value="PF">{t("creators.form.person_pf")}</option>
                </select>
              </Field>
              <Field
                label={form.person_type === "PF" ? "IDNP" : "IDNO"}
                error={fieldError("idno")}
                hint={form.person_type === "PF" ? "Codul personal (13 cifre)." : "Codul fiscal al companiei (13 cifre)."}
              >
                <Input value={form.idno} onChange={(event) => set("idno", event.target.value)} inputMode="numeric" className="font-mono" />
              </Field>
              <Field label={t("creators.form.legal_address")} error={fieldError("legal_address")} className="md:col-span-2">
                <Input value={form.legal_address} onChange={(event) => set("legal_address", event.target.value)} placeholder="str. Ștefan cel Mare 1, MD-2001, Chișinău" />
              </Field>
            </Section>

            <Section title={t("creators.form.content_ids")}>
              <div className="md:col-span-2">
                <ContentMultiSelect
                  items={contentOptions}
                  selectedIds={form.content_ids}
                  onChange={(content_ids) => set("content_ids", content_ids)}
                  holderByContent={holderByContent}
                  currentHolderId={editing?.id ?? null}
                />
              </div>
            </Section>

            <Section title="TVA">
              <div className="md:col-span-2">
                <FiscalStatusFields
                  showPersonType={false}
                  value={{ person_type: form.person_type, tax_residency: form.tax_residency, vat_status: form.vat_status, vat_deductible: form.vat_deductible, vat_rate: form.invoice_vat_rate }}
                  errors={{ vat_status: fieldError("vat_status"), vat_deductible: fieldError("vat_deductible"), vat_rate: fieldError("vat_rate") ?? fieldError("invoice_vat_rate"), tax_residency: fieldError("tax_residency") }}
                  onChange={(value) => setForm((current) => ({ ...current, tax_residency: value.tax_residency, vat_status: value.vat_status, vat_deductible: value.vat_deductible, invoice_vat_rate: value.vat_rate }))}
                />
              </div>
              {form.vat_status === "payer" ? (
                <Field label={t("creators.form.vat_code")} error={fieldError("vat_code")}>
                  <Input value={form.vat_code} onChange={(event) => set("vat_code", event.target.value)} className="font-mono" />
                </Field>
              ) : null}
            </Section>

            <Section title="Date bancare">
              <Field label={t("creators.form.iban")} error={fieldError("iban")} className="md:col-span-2">
                <Input value={form.iban} onChange={(event) => set("iban", event.target.value)} placeholder="MD24 AG00 0225 1000 1310 4168" className="font-mono" />
              </Field>
              <Field label={t("creators.form.bank_name")} error={fieldError("bank_name")}>
                <Input value={form.bank_name} onChange={(event) => set("bank_name", event.target.value)} placeholder="Moldova Agroindbank" />
              </Field>
              <Field label={t("creators.form.bank_swift")} error={fieldError("bank_swift")}>
                <Input value={form.bank_swift} onChange={(event) => set("bank_swift", event.target.value)} placeholder="AGRNMD2X" className="font-mono uppercase" />
              </Field>
            </Section>

            <Section title="Cont de acces">
              <div className="md:col-span-2">
                {editing ? (
                  <AccessCard holder={editing} users={availableUserOptions} defaultEmail={form.email} onUpdated={applyAccess} />
                ) : (
                  <AccessChoice
                    mode={form.access_mode}
                    email={form.access_email}
                    fallbackEmail={form.email}
                    users={availableUserOptions}
                    userId={form.user_id ? Number(form.user_id) : null}
                    errors={{ email: fieldError("access_email") ?? fieldError("email"), user: fieldError("user_id") }}
                    onChange={(patch) => {
                      // Picking an account fills an empty contact with its person (still editable).
                      const picked = patch.user_id ? userOptions.find((user) => user.id === Number(patch.user_id)) : undefined;
                      setForm((current) => {
                        const next = { ...current, ...patch };
                        if (!picked || current.contact_person.trim() || current.email.trim()) return next;
                        return { ...next, contact_person: picked.name, email: picked.email, phone: current.phone || picked.phone || "" };
                      });
                      if (picked && !form.contact_person.trim() && !form.email.trim()) setContactSource("account");
                    }}
                  />
                )}
              </div>
            </Section>

            <Section title="Contact">
              <div className="space-y-2 md:col-span-2" role="radiogroup" aria-label="Cine este persoana de contact">
                <p className="text-sm text-muted-foreground">
                  Cu cine vorbim despre contract, rapoarte și plăți?
                </p>
                <div className="grid gap-2 sm:grid-cols-2">
                  <ContactChoice
                    checked={contactSource === "account"}
                    disabled={!accountPerson}
                    title="Titularul contului de acces"
                    description={
                      accountPerson
                        ? `Folosim datele lui ${accountPerson.name || accountPerson.email} (${accountPerson.email}).`
                        : "Leagă întâi un cont în „Cont de acces” de mai sus."
                    }
                    onSelect={fillContactFromAccount}
                  />
                  <ContactChoice
                    checked={contactSource === "other"}
                    title="O altă persoană"
                    description="De ex. directorul sau contabilul companiei. Completezi datele de mai jos."
                    onSelect={chooseOtherContact}
                  />
                </div>
              </div>
              <Field label={t("creators.form.contact_person")} error={fieldError("contact_person")}>
                <Input value={form.contact_person} onChange={(event) => set("contact_person", event.target.value)} />
              </Field>
              <Field label={t("creators.form.phone")} error={fieldError("phone")}>
                <Input type="tel" value={form.phone} onChange={(event) => set("phone", event.target.value)} placeholder="+373 ..." />
              </Field>
              <Field label={t("creators.form.email")} error={fieldError("email")}>
                <Input type="email" value={form.email} onChange={(event) => set("email", event.target.value)} />
              </Field>
              <Field label={t("creators.form.platform_fee_percent")} error={fieldError("platform_fee_percent")}>
                <Input
                  type="number"
                  min={0}
                  max={100}
                  value={form.platform_fee_percent}
                  onChange={(event) => set("platform_fee_percent", Number(event.target.value))}
                />
              </Field>
              <label className="flex items-center justify-between gap-4 rounded-lg border p-4">
                <div className="space-y-1">
                  <span className="text-sm font-medium">{t("common.active")}</span>
                  <p className="text-xs text-muted-foreground">Titularul poate primi filme și rapoarte.</p>
                </div>
                <Switch checked={form.is_active} onCheckedChange={(checked) => set("is_active", checked)} />
              </label>
            </Section>
        </div>
      </Modal>

      <Modal
        isOpen={Boolean(statementsFor)}
        onClose={() => setStatementsFor(null)}
        title={statementsFor ? `${t("creators.statements")} — ${statementsFor.name}` : t("creators.statements")}
        size="lg"
      >
        {statementDetail ? (
          <StatementDetailView detail={statementDetail} onBack={() => setStatementDetail(null)} />
        ) : statements.length === 0 ? (
          <div className="text-sm text-muted-foreground">Nu există statemente încă.</div>
        ) : (
          <div className="space-y-3">
            <p className="text-xs text-muted-foreground">Apasă pe o lună ca să vezi detaliile pe fiecare film.</p>
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Lună</TableHead>
                  <TableHead className="text-right">Venit USD</TableHead>
                  <TableHead className="text-right">Costuri USD</TableHead>
                  <TableHead className="text-right">Plată USD</TableHead>
                  <TableHead className="text-right">Profit USD</TableHead>
                  <TableHead>Status</TableHead>
                  <TableHead className="w-8" />
                </TableRow>
              </TableHeader>
              <TableBody>
                {statements.map((statement) => (
                  <TableRow
                    key={statement.id}
                    className="cursor-pointer"
                    tabIndex={0}
                    onClick={() => void openStatement(statement.id)}
                    onKeyDown={(event) => {
                      if (event.key === "Enter" || event.key === " ") {
                        event.preventDefault();
                        void openStatement(statement.id);
                      }
                    }}
                  >
                    <TableCell className="font-medium">{monthName(statement.month)}</TableCell>
                    <TableCell className="text-right tabular-nums">{statement.revenue_usd.toFixed(2)}</TableCell>
                    <TableCell className="text-right tabular-nums">{statement.costs_usd.toFixed(2)}</TableCell>
                    <TableCell className="text-right tabular-nums">{statement.payout_usd.toFixed(2)}</TableCell>
                    <TableCell className="text-right tabular-nums">{statement.profit_usd.toFixed(2)}</TableCell>
                    <TableCell>{statement.is_locked ? "Închisă" : "Deschisă"}</TableCell>
                    <TableCell className="text-right text-muted-foreground">
                      {loadingStatementId === statement.id ? "…" : <ChevronRightIcon className="ml-auto h-4 w-4" />}
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
        )}
      </Modal>
    </div>
  );
}

const accessDate = new Intl.DateTimeFormat("ro-RO", { day: "2-digit", month: "2-digit", year: "numeric", hour: "2-digit", minute: "2-digit" });
const fmtDate = (value: string | null | undefined) => (value ? accessDate.format(new Date(value)) : "—");

function accessNotice(name: string, response: HolderAccessResult): string {
  const mode = response.access_result?.mode;
  if (mode === "invited") return `Titularul ${name} a fost creat. Invitația a plecat pe ${response.access.invitation?.email}; contul se creează și se leagă când o acceptă.`;
  if (mode === "linked") return `Titularul ${name} a fost creat și legat de contul existent ${response.access.user?.email} (are acum rolul Producer).`;
  return response.access.user ? `Titularul ${name} a fost creat și legat de ${response.access.user.email}.` : `Titularul ${name} a fost creat, fără cont de acces.`;
}

function errorMessage(error: unknown, fallback: string) {
  const apiError = error as ApiRequestError;
  return Object.values(apiError?.errors ?? {})[0]?.[0] ?? apiError?.message ?? fallback;
}

/** The account state in the list: linked, invited (pending or expired) or none. */
function AccessSummary({ access }: { access?: HolderAccess }) {
  if (access?.user) {
    return (
      <div className="flex items-center gap-2 text-xs">
        <UserCheckIcon className="h-4 w-4 shrink-0 text-emerald-600" />
        <span className="truncate" title={access.user.email}>{access.user.email}</span>
      </div>
    );
  }
  if (access?.invitation) {
    return (
      <div className={`flex items-center gap-2 text-xs ${access.invitation.is_expired ? "text-destructive" : "text-amber-700"}`}>
        <ClockIcon className="h-4 w-4 shrink-0" />
        <span className="whitespace-nowrap">{access.invitation.is_expired ? "Invitație expirată" : "Invitație trimisă"}</span>
      </div>
    );
  }
  return (
    <div className="flex items-center gap-2 text-xs text-muted-foreground">
      <UserXIcon className="h-4 w-4 shrink-0" />
      Fără cont
    </div>
  );
}

const ACCESS_OPTIONS: Array<{ value: AccessMode; title: string; description: string }> = [
  { value: "invite", title: "Creează cont și trimite invitație", description: "Titularul primește un email, își alege parola și vede doar filmele și rapoartele lui." },
  { value: "user", title: "Leagă de un utilizator existent", description: "Contul primește rolul Producer și acces la datele acestui titular." },
  { value: "none", title: "Fără cont", description: "Doar evidență și rapoarte trimise de echipă; contul se poate crea oricând." },
];

/** The three ways to give a titular access, as radio cards; the same in "add" and "edit". */
function AccessOptions({ mode, onSelect }: { mode: AccessMode; onSelect: (mode: AccessMode) => void }) {
  return (
    <div className="grid gap-2" role="radiogroup" aria-label="Cont de acces">
      {ACCESS_OPTIONS.map((option) => (
        <button
          key={option.value}
          type="button"
          role="radio"
          aria-checked={mode === option.value}
          onClick={() => onSelect(option.value)}
          className={`rounded-lg border p-3 text-left transition ${mode === option.value ? "border-foreground bg-muted/60 ring-1 ring-foreground" : "hover:border-foreground/40"}`}
        >
          <span className="flex items-center gap-2 text-sm font-medium">
            <span className={`flex h-4 w-4 shrink-0 items-center justify-center rounded-full border ${mode === option.value ? "border-foreground" : "border-input"}`}>
              {mode === option.value ? <span className="h-2 w-2 rounded-full bg-foreground" /> : null}
            </span>
            {option.title}
          </span>
          <span className="mt-1 block text-xs text-muted-foreground">{option.description}</span>
        </button>
      ))}
    </div>
  );
}

/** "Cont de acces" when adding a titular. */
function AccessChoice({
  mode, email, fallbackEmail, users, userId, errors, onChange,
}: {
  mode: AccessMode;
  email: string;
  fallbackEmail: string;
  users: AdminUser[];
  userId: number | null;
  errors: { email?: string; user?: string };
  onChange: (patch: Partial<HolderForm>) => void;
}) {
  return (
    <div className="space-y-3">
      <AccessOptions mode={mode} onSelect={(value) => onChange({ access_mode: value })} />
      {mode === "invite" ? (
        <Field label="Emailul pe care se trimite invitația" error={errors.email} hint="Dacă există deja un cont cu acest email, titularul se leagă direct de el, fără invitație.">
          <Input type="email" value={email} placeholder={fallbackEmail || "nume@companie.md"} onChange={(event) => onChange({ access_email: event.target.value })} />
        </Field>
      ) : null}
      {mode === "user" ? (
        <Field label="Utilizator" error={errors.user}>
          <UserSelect users={users} selectedId={userId} onChange={(user) => onChange({ user_id: user?.id ?? "" })} />
        </Field>
      ) : null}
    </div>
  );
}

/** "Cont de acces" when editing: the current state and its actions, applied right away. */
function AccessCard({
  holder, users, defaultEmail, onUpdated,
}: {
  holder: RightsHolder;
  users: AdminUser[];
  defaultEmail: string;
  onUpdated: (holderId: number, result: HolderAccessResult, message: string) => void;
}) {
  const access = holder.access ?? { user: null, invitation: null };
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [email, setEmail] = useState(defaultEmail);
  const [linkUserId, setLinkUserId] = useState<number | null>(null);
  const [mode, setMode] = useState<AccessMode>("none");

  async function run(key: string, action: () => Promise<HolderAccessResult>, message: (result: HolderAccessResult) => string, confirmText?: string) {
    if (confirmText && !window.confirm(confirmText)) return;
    setBusy(key);
    setError(null);
    try {
      const result = await action();
      onUpdated(holder.id, result, message(result));
    } catch (actionError) {
      setError(errorMessage(actionError, "Acțiunea nu a reușit."));
    } finally {
      setBusy(null);
    }
  }

  const invite = () => run("invite", () => adminApi.inviteHolderAccess(holder.id, { email: email.trim() || null }), (result) =>
    result.access_result?.mode === "linked"
      ? `${holder.name} a fost legat de contul existent ${result.access.user?.email}.`
      : `Invitația pentru ${holder.name} a plecat pe ${result.access.invitation?.email}.`);

  return (
    <div className={`space-y-3 ${access.user || access.invitation ? "rounded-lg border p-4" : ""}`}>
      {error ? <p className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">{error}</p> : null}

      {access.user ? (
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div className="flex items-center gap-3">
            <div className="flex h-10 w-10 items-center justify-center rounded-md border bg-emerald-50 text-emerald-700">
              <UserCheckIcon className="h-5 w-5" />
            </div>
            <div>
              <p className="text-sm font-medium">{access.user.name}</p>
              <p className="text-xs text-muted-foreground">{access.user.email}</p>
              <p className="text-xs text-muted-foreground">
                {access.user.status === "active" ? "Activ" : access.user.status === "suspended" ? "Suspendat" : "Așteaptă confirmarea"}
                {" · "}ultima activitate {fmtDate(access.user.last_seen_at)}
              </p>
            </div>
          </div>
          <div className="flex flex-wrap gap-2">
            <Button asChild variant="outline" size="sm">
              <Link to="/users">Vezi în Utilizatori</Link>
            </Button>
            <Button
              variant="outline"
              size="sm"
              disabled={busy !== null}
              onClick={() => void run("unlink", () => adminApi.unlinkHolderAccess(holder.id), () => `Contul ${access.user?.email} nu mai e legat de ${holder.name}. Contul nu a fost șters.`,
                `Dezlegi contul ${access.user?.email} de ${holder.name}? Contul rămâne, dar nu mai vede filmele și rapoartele acestui titular.`)}
            >
              <UnlinkIcon className="h-4 w-4" />
              {busy === "unlink" ? "Se dezleagă..." : "Dezleagă contul"}
            </Button>
          </div>
        </div>
      ) : access.invitation ? (
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div className="flex items-center gap-3">
            <div className={`flex h-10 w-10 items-center justify-center rounded-md border ${access.invitation.is_expired ? "bg-red-50 text-destructive" : "bg-amber-50 text-amber-700"}`}>
              <MailIcon className="h-5 w-5" />
            </div>
            <div>
              <p className="text-sm font-medium">{access.invitation.is_expired ? "Invitația a expirat" : "Invitație trimisă, în așteptare"}</p>
              <p className="text-xs text-muted-foreground">{access.invitation.email}</p>
              <p className="text-xs text-muted-foreground">Trimisă {fmtDate(access.invitation.created_at)} · {access.invitation.is_expired ? "a expirat" : "expiră"} {fmtDate(access.invitation.expires_at)}</p>
            </div>
          </div>
          <div className="flex flex-wrap gap-2">
            <Button
              size="sm"
              disabled={busy !== null}
              onClick={() => void run("resend", () => adminApi.resendHolderAccess(holder.id), (result) => `Invitație nouă trimisă pe ${result.access.invitation?.email ?? access.invitation?.email}; linkul vechi nu mai funcționează.`)}
            >
              <SendIcon className="h-4 w-4" />
              {busy === "resend" ? "Se trimite..." : "Retrimite invitația"}
            </Button>
            <Button
              variant="outline"
              size="sm"
              disabled={busy !== null}
              onClick={() => void run("cancel", () => adminApi.unlinkHolderAccess(holder.id), () => `Invitația pentru ${holder.name} a fost anulată.`, "Anulezi invitația? Linkul din email nu va mai funcționa.")}
            >
              <XIcon className="h-4 w-4" />
              Anulează
            </Button>
          </div>
        </div>
      ) : (
        <div className="space-y-3">
          <AccessOptions mode={mode} onSelect={setMode} />
          {mode === "invite" ? (
            <Field label="Emailul pe care se trimite invitația" hint="Dacă există deja un cont cu acest email, titularul se leagă direct de el, fără invitație. Se aplică imediat, fără „Salvează”.">
              <div className="flex flex-col gap-2 sm:flex-row">
                <Input type="email" value={email} onChange={(event) => setEmail(event.target.value)} placeholder="nume@companie.md" />
                <Button className="shrink-0" disabled={busy !== null || !email.trim()} onClick={() => void invite()}>
                  <SendIcon className="h-4 w-4" />
                  {busy === "invite" ? "Se trimite..." : "Trimite invitația"}
                </Button>
              </div>
            </Field>
          ) : null}
          {mode === "user" ? (
            <Field label="Utilizator" hint="Se aplică imediat, fără „Salvează”.">
              <div className="flex flex-col gap-2 sm:flex-row">
                <div className="min-w-0 flex-1"><UserSelect users={users} selectedId={linkUserId} onChange={(user) => setLinkUserId(user?.id ?? null)} /></div>
                <Button
                  className="shrink-0"
                  disabled={busy !== null || linkUserId === null}
                  onClick={() => linkUserId !== null && void run("link", () => adminApi.linkHolderAccess(holder.id, linkUserId), (result) => `${holder.name} a fost legat de ${result.access.user?.email}.`)}
                >
                  <LinkIcon className="h-4 w-4" />
                  {busy === "link" ? "Se leagă..." : "Leagă"}
                </Button>
              </div>
            </Field>
          ) : null}
        </div>
      )}
    </div>
  );
}

const monthName = (month: string) => {
  const [year, m] = month.split("-").map(Number);
  if (!year || !m) return month;
  const label = new Date(year, m - 1, 1).toLocaleDateString("ro-RO", { month: "long", year: "numeric" });
  return label.charAt(0).toUpperCase() + label.slice(1);
};

function formatWatchTime(seconds: number) {
  const hours = Math.floor(seconds / 3600);
  const minutes = Math.round((seconds % 3600) / 60);
  return hours > 0 ? `${hours}h ${minutes}m` : `${minutes}m`;
}

function StatementDetailView({
  detail,
  onBack,
}: {
  detail: Awaited<ReturnType<typeof adminApi.getCreatorStatementDetail>>;
  onBack: () => void;
}) {
  const { statement, items } = detail;
  const usd = (value: number) => value.toFixed(2);
  const totals = [
    { label: "Venit", value: statement.revenue_usd, tone: "" },
    { label: "Costuri", value: statement.costs_usd, tone: "" },
    { label: "Plată titular", value: statement.payout_usd, tone: "text-emerald-700 dark:text-emerald-400" },
    { label: "Profit", value: statement.profit_usd, tone: "" },
  ];

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <Button variant="ghost" size="sm" className="-ml-2" onClick={onBack}>
          <ArrowLeftIcon className="h-4 w-4" />
          Toate lunile
        </Button>
        <span className="text-sm text-muted-foreground">
          {monthName(statement.month)} · {statement.is_locked ? "închisă" : "deschisă"} · comision platformă {statement.platform_fee_percent}%
        </span>
      </div>

      <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
        {totals.map((item) => (
          <div key={item.label} className="rounded-lg border p-3">
            <p className="text-xs text-muted-foreground">{item.label}</p>
            <p className={`mt-1 text-lg font-semibold tabular-nums ${item.tone}`}>{usd(item.value)} USD</p>
          </div>
        ))}
      </div>

      {items.length === 0 ? (
        <p className="rounded-lg border border-dashed p-6 text-center text-sm text-muted-foreground">
          Nu există detalii pe filme pentru această lună.
        </p>
      ) : (
        <div className="divide-y rounded-lg border">
          {items.map((item) => (
            <div key={item.id} className="space-y-2 p-3">
              <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                  <p className="font-medium">{item.title}</p>
                  <p className="text-xs text-muted-foreground">
                    {[item.format, `${item.views} vizionări`, formatWatchTime(item.watch_time_seconds), `${item.bandwidth_gb.toFixed(2)} GB`]
                      .filter(Boolean)
                      .join(" · ")}
                  </p>
                </div>
                <div className="text-right">
                  <p className="text-xs text-muted-foreground">Plată titular</p>
                  <p className="font-semibold tabular-nums text-emerald-700 dark:text-emerald-400">{usd(item.payout_usd)} USD</p>
                </div>
              </div>
              <dl className="grid grid-cols-2 gap-x-4 gap-y-1 text-xs sm:grid-cols-4">
                <div><dt className="text-muted-foreground">Venit</dt><dd className="tabular-nums">{usd(item.revenue_usd)}</dd></div>
                <div>
                  <dt className="text-muted-foreground">Costuri</dt>
                  <dd className="tabular-nums" title={`Stocare ${usd(item.storage_cost_usd)} · livrare ${usd(item.delivery_cost_usd)} · DRM ${usd(item.drm_cost_usd)}`}>
                    {usd(item.costs_usd)}
                  </dd>
                </div>
                <div><dt className="text-muted-foreground">Stocare / livrare / DRM</dt><dd className="tabular-nums">{usd(item.storage_cost_usd)} / {usd(item.delivery_cost_usd)} / {usd(item.drm_cost_usd)}</dd></div>
                <div><dt className="text-muted-foreground">Profit</dt><dd className="tabular-nums">{usd(item.profit_usd)}</dd></div>
              </dl>
            </div>
          ))}
        </div>
      )}
      <p className="text-xs text-muted-foreground">
        Sume în USD. Plata titularului se împarte pe filme proporțional cu venitul fiecăruia, deci rândurile însumate dau totalul lunii.
      </p>
    </div>
  );
}

function ContactChoice({
  checked,
  disabled = false,
  title,
  description,
  onSelect,
}: {
  checked: boolean;
  disabled?: boolean;
  title: string;
  description: string;
  onSelect: () => void;
}) {
  return (
    <button
      type="button"
      role="radio"
      aria-checked={checked}
      disabled={disabled}
      onClick={onSelect}
      className={`flex items-start gap-3 rounded-lg border p-3 text-left transition-colors disabled:cursor-not-allowed disabled:opacity-60 ${
        checked ? "border-primary bg-primary/5 ring-1 ring-primary" : "hover:bg-muted/50"
      }`}
    >
      <span
        className={`mt-0.5 flex h-4 w-4 shrink-0 items-center justify-center rounded-full border ${
          checked ? "border-primary" : "border-input"
        }`}
      >
        {checked ? <span className="h-2 w-2 rounded-full bg-primary" /> : null}
      </span>
      <span className="min-w-0">
        <span className="block text-sm font-medium">{title}</span>
        <span className="mt-0.5 block break-words text-xs text-muted-foreground">{description}</span>
      </span>
    </button>
  );
}

/** Closes a dropdown when the user clicks or taps anywhere outside it, or presses Escape. */
function useDismiss(ref: RefObject<HTMLElement>, isOpen: boolean, close: () => void) {
  useEffect(() => {
    if (!isOpen) return;
    const onPointerDown = (event: PointerEvent) => {
      if (ref.current && !ref.current.contains(event.target as Node)) close();
    };
    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") {
        // Only the dropdown closes, not the dialog around it.
        event.stopPropagation();
        close();
      }
    };
    document.addEventListener("pointerdown", onPointerDown);
    document.addEventListener("keydown", onKeyDown, true);
    return () => {
      document.removeEventListener("pointerdown", onPointerDown);
      document.removeEventListener("keydown", onKeyDown, true);
    };
  }, [ref, isOpen, close]);
}

function Section({ title, children }: { title: string; children: ReactNode }) {
  return (
    <section className="space-y-3">
      <h3 className="text-xs font-semibold uppercase tracking-[0.14em] text-muted-foreground">{title}</h3>
      <div className="grid gap-4 md:grid-cols-2">{children}</div>
    </section>
  );
}

function Field({
  label,
  children,
  error,
  hint,
  className = "",
}: {
  label: string;
  children: ReactNode;
  error?: string;
  hint?: string;
  className?: string;
}) {
  return (
    <div className={`space-y-2 ${className}`}>
      <Label>{label}</Label>
      {children}
      {error ? <p className="text-xs text-destructive">{error}</p> : hint ? <p className="text-xs text-muted-foreground">{hint}</p> : null}
    </div>
  );
}

function UserSelect({
  users,
  selectedId,
  onChange,
}: {
  users: AdminUser[];
  selectedId: number | null;
  onChange: (user: AdminUser | null) => void;
}) {
  const [isOpen, setIsOpen] = useState(false);
  const [query, setQuery] = useState("");
  const containerRef = useRef<HTMLDivElement>(null);
  const closePicker = useMemo(() => () => setIsOpen(false), []);
  useDismiss(containerRef, isOpen, closePicker);
  const selectedUser = users.find((user) => user.id === selectedId) ?? null;
  const filteredUsers = useMemo(() => {
    const needle = query.trim().toLowerCase();

    return users.filter((user) => {
      if (!needle) return true;

      return [user.name, user.email, user.status, ...user.roles.map((role) => role.name)]
        .join(" ")
        .toLowerCase()
        .includes(needle);
    });
  }, [query, users]);

  return (
    <div ref={containerRef} className="relative">
      <Button
        type="button"
        variant="outline"
        className="h-10 w-full justify-between px-3 text-left"
        onClick={() => setIsOpen((value) => !value)}
      >
        <span className={selectedUser ? "truncate text-sm" : "truncate text-sm text-muted-foreground"}>
          {selectedUser ? `${selectedUser.name} • ${selectedUser.email}` : "Alege utilizator existent"}
        </span>
        <ChevronsUpDownIcon className="h-4 w-4 shrink-0 text-muted-foreground" />
      </Button>

      {isOpen ? (
        <div className="absolute left-0 top-11 z-40 w-full min-w-[min(340px,calc(100vw-2rem))] overflow-hidden rounded-xl border bg-popover shadow-xl">
          <div className="flex items-center gap-2 border-b px-3 py-2">
            <SearchIcon className="h-4 w-4 text-muted-foreground" />
            <input
              value={query}
              onChange={(event) => setQuery(event.target.value)}
              placeholder="Caută după nume, email sau rol..."
              className="h-8 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
              autoFocus
            />
          </div>

          {selectedId ? (
            <button
              type="button"
              onClick={() => {
                onChange(null);
                setIsOpen(false);
                setQuery("");
              }}
              className="flex w-full items-center px-3 py-2 text-left text-sm text-muted-foreground hover:bg-muted"
            >
              Fără cont login asociat
            </button>
          ) : null}

          <div className="admin-scrollbar max-h-72 overflow-y-auto p-1">
            {filteredUsers.map((user) => {
              const checked = user.id === selectedId;

              return (
                <button
                  key={user.id}
                  type="button"
                  onClick={() => {
                    onChange(user);
                    setIsOpen(false);
                    setQuery("");
                  }}
                  className="flex w-full items-center gap-3 rounded-lg px-2 py-2 text-left text-sm hover:bg-muted"
                >
                  <span className={`flex h-4 w-4 shrink-0 items-center justify-center rounded border ${checked ? "border-primary bg-primary text-primary-foreground" : "border-input"}`}>
                    {checked ? <CheckIcon className="h-3 w-3" /> : null}
                  </span>
                  <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-md border bg-muted text-xs font-medium">
                    {user.name.charAt(0).toUpperCase()}
                  </div>
                  <div className="min-w-0 flex-1">
                    <p className="truncate font-medium">{user.name}</p>
                    <p className="truncate text-xs text-muted-foreground">
                      {user.email} • {user.status} • {user.roles.map((role) => role.name).join(", ") || "fără rol"}
                    </p>
                  </div>
                </button>
              );
            })}

            {filteredUsers.length === 0 ? (
              <p className="px-3 py-8 text-center text-sm text-muted-foreground">
                Nu am găsit utilizatori disponibili.
              </p>
            ) : null}
          </div>
        </div>
      ) : null}
    </div>
  );
}

function ContentMultiSelect({
  items,
  selectedIds,
  onChange,
  holderByContent,
  currentHolderId,
}: {
  items: AdminContent[];
  selectedIds: number[];
  onChange: (ids: number[]) => void;
  holderByContent: Map<number, { id: number; name: string }>;
  currentHolderId: number | null;
}) {
  const [isOpen, setIsOpen] = useState(false);
  const [query, setQuery] = useState("");
  const containerRef = useRef<HTMLDivElement>(null);
  const closePicker = useMemo(() => () => setIsOpen(false), []);
  useDismiss(containerRef, isOpen, closePicker);
  const selectedItems = useMemo(
    () => selectedIds.map((id) => items.find((item) => item.id === id)).filter((item): item is AdminContent => Boolean(item)),
    [items, selectedIds],
  );
  const filteredItems = useMemo(() => {
    const needle = query.trim().toLowerCase();

    return items
      .filter((item) => {
        if (!needle) return true;

        return [
          item.localized_title,
          item.original_title,
          item.slug,
          item.movie_id ?? "",
          item.release_year ? String(item.release_year) : "",
        ]
          .join(" ")
          .toLowerCase()
          .includes(needle);
      })
      .slice(0, 80);
  }, [items, query]);

  function toggleContent(contentId: number) {
    if (selectedIds.includes(contentId)) {
      onChange(selectedIds.filter((id) => id !== contentId));
      return;
    }

    onChange([...selectedIds, contentId]);
  }

  return (
    <div ref={containerRef} className="relative space-y-3">
      <Button
        type="button"
        variant="outline"
        className="h-auto min-h-10 w-full justify-between whitespace-normal px-3 py-2 text-left"
        onClick={() => setIsOpen((value) => !value)}
      >
        <span className="text-sm text-muted-foreground">
          {selectedIds.length > 0 ? `${selectedIds.length} filme selectate` : "Alege filme din catalog"}
        </span>
        <ChevronsUpDownIcon className="h-4 w-4 shrink-0 text-muted-foreground" />
      </Button>

      {isOpen ? (
        <div className="absolute right-0 top-11 z-30 w-full overflow-hidden rounded-xl border bg-popover shadow-xl">
          <div className="flex items-center gap-2 border-b px-3 py-2">
            <SearchIcon className="h-4 w-4 text-muted-foreground" />
            <input
              value={query}
              onChange={(event) => setQuery(event.target.value)}
              placeholder="Caută după titlu, slug sau an..."
              className="h-8 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
              autoFocus
            />
          </div>

          <div className="admin-scrollbar max-h-80 overflow-y-auto p-1">
            {filteredItems.map((item) => {
              const checked = selectedIds.includes(item.id);

              return (
                <button
                  key={item.id}
                  type="button"
                  onClick={() => toggleContent(item.id)}
                  className="flex w-full items-center gap-3 rounded-lg px-2 py-2 text-left text-sm hover:bg-muted"
                >
                  <span className={`flex h-4 w-4 shrink-0 items-center justify-center rounded border ${checked ? "border-primary bg-primary text-primary-foreground" : "border-input"}`}>
                    {checked ? <CheckIcon className="h-3 w-3" /> : null}
                  </span>
                  <div className="h-12 w-9 shrink-0 overflow-hidden rounded-md border bg-muted">
                    {item.poster_url ? (
                      <img src={item.poster_url} alt={item.localized_title} className="h-full w-full object-cover" />
                    ) : null}
                  </div>
                  <div className="min-w-0 flex-1">
                    <p className="truncate font-medium">{item.localized_title}</p>
                    <p className="truncate text-xs text-muted-foreground">
                      {item.type} • {item.status} • {item.release_year ?? "fără an"} • /{item.slug}
                    </p>
                    {(() => {
                      const holder = holderByContent.get(item.id);
                      if (!holder || holder.id === currentHolderId) return null;
                      return (
                        <p className="truncate text-xs text-amber-600">
                          Titular acum: {holder.name}{checked ? " — va fi mutat aici" : ""}
                        </p>
                      );
                    })()}
                  </div>
                </button>
              );
            })}

            {filteredItems.length === 0 ? (
              <p className="px-3 py-8 text-center text-sm text-muted-foreground">Nu am găsit filme pentru căutarea asta.</p>
            ) : null}
          </div>
        </div>
      ) : null}

      {selectedItems.length > 0 ? (
        <div className="flex max-h-40 flex-wrap gap-2 overflow-y-auto rounded-lg border bg-muted/30 p-3">
          {selectedItems.map((item) => (
            <span key={item.id} className="inline-flex max-w-full items-center gap-2 rounded-full border bg-background px-2.5 py-1 text-xs">
              <span className="truncate">{item.localized_title}</span>
              <button
                type="button"
                className="text-muted-foreground hover:text-foreground"
                onClick={() => onChange(selectedIds.filter((id) => id !== item.id))}
                aria-label={`Elimină ${item.localized_title}`}
              >
                <XIcon className="h-3.5 w-3.5" />
              </button>
            </span>
          ))}
        </div>
      ) : (
        <p className="rounded-lg border border-dashed px-3 py-6 text-center text-sm text-muted-foreground">
          Niciun film alocat încă.
        </p>
      )}

      <p className="text-xs text-muted-foreground">
        Un film are un singur titular: dacă alegi un film al altui titular, el trece la acesta. Titularul se poate schimba și din pagina filmului.
      </p>
    </div>
  );
}
