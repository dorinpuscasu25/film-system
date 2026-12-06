import React from "react";
import { AlertTriangleIcon, BanknoteIcon, CheckCircle2Icon, LoaderCircleIcon, LockIcon, Trash2Icon } from "lucide-react";
import { Modal } from "../../components/shared/Modal";
import { Button } from "../../components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "../../components/ui/card";
import { Input } from "../../components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../../components/ui/table";
import { adminApi } from "../../lib/api";
import { cn } from "../../lib/utils";

export type Statement = {
  holder: { id: number; code: string | null; name: string };
  month: string;
  previous_balance: number; current_net: number; current_adjustments: number; paid_in_month: number; total: number;
  pending_settlement: number; exigible: number; min_payout: number; contract_ended: boolean; unvalidated_sales: number;
  available: number; paid_for_month: number; remaining_to_pay: number; carried_over: number; carried_over_after_payment: number;
  below_minimum: boolean; fiscal_document_received: boolean;
  payouts: Array<{ id: number; amount: number; paid_at: string; reference: string | null; fiscal_document_received: boolean; fiscal_document_reference: string | null }>;
};
type SettlementsData = {
  month: string;
  period: { status: "open" | "closed"; closed_at: string | null };
  statements: Statement[];
  adjustments: Array<{ id: number; content_title: string | null; original_month: string | null; kind: string; net_amount: number; reason: string | null }>;
};
type UnvalidatedData = {
  items: Array<{ id: string; film: string; purchased_at: string; gross_amount: number; calculation_status: string; holders: Array<{ id: number; name: string; reason: string; reason_label: string | null }> }>;
};

function money(value: number) {
  return new Intl.NumberFormat("ro-MD", { style: "currency", currency: "MDL", maximumFractionDigits: 2 }).format(value || 0);
}
function previousMonth() {
  const date = new Date(); date.setDate(1); date.setMonth(date.getMonth() - 1);
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, "0")}`;
}
function monthLabel(month: string) {
  const [year, m] = month.split("-").map(Number);
  return new Date(year, m - 1, 1).toLocaleDateString("ro-MD", { month: "long", year: "numeric" });
}

/**
 * Decontări titulari (spec §14.5): balance carried over, current net, payouts, amounts pending from
 * Apple, the payout threshold and what can be paid now. Managers record payouts and close months.
 */
export function Settlements({ canManage, onError }: { canManage: boolean; onError: (message: string | null) => void }) {
  const [month, setMonth] = React.useState(previousMonth());
  const [data, setData] = React.useState<SettlementsData | null>(null);
  const [unvalidated, setUnvalidated] = React.useState<UnvalidatedData["items"]>([]);
  const [loading, setLoading] = React.useState(true);
  const [busy, setBusy] = React.useState(false);
  const [payoutFor, setPayoutFor] = React.useState<Statement | null>(null);

  const load = React.useCallback(async () => {
    setLoading(true); onError(null);
    try {
      const [settlements, pending] = await Promise.all([
        adminApi.getReportingSettlements<SettlementsData>(month),
        adminApi.getUnvalidatedSales<UnvalidatedData>(),
      ]);
      setData(settlements); setUnvalidated(pending.items);
    } catch (error) { onError(error instanceof Error ? error.message : "Decontările nu au putut fi încărcate."); }
    finally { setLoading(false); }
  }, [month, onError]);
  React.useEffect(() => { void load(); }, [load]);

  const closeMonth = async () => {
    if (!window.confirm(`Închizi ${monthLabel(month)}? După închidere, vânzările lunii nu se mai recalculează; orice corecție ulterioară apare ca regularizare în luna curentă.`)) return;
    setBusy(true); onError(null);
    try { await adminApi.closeReportingPeriod(month); await load(); }
    catch (error) { onError(error instanceof Error ? error.message : "Luna nu a putut fi închisă."); }
    finally { setBusy(false); }
  };
  const toggleDocument = async (payoutId: number, received: boolean) => {
    setBusy(true);
    try { await adminApi.updateHolderPayout(payoutId, { fiscal_document_received: received }); await load(); }
    catch (error) { onError(error instanceof Error ? error.message : "Plata nu a putut fi actualizată."); }
    finally { setBusy(false); }
  };
  const removePayout = async (payoutId: number) => {
    if (!window.confirm("Ștergi această plată?")) return;
    setBusy(true);
    try { await adminApi.deleteHolderPayout(payoutId); await load(); }
    catch (error) { onError(error instanceof Error ? error.message : "Plata nu a putut fi ștearsă."); }
    finally { setBusy(false); }
  };

  const closed = data?.period.status === "closed";
  const monthUnvalidated = unvalidated.filter((item) => item.purchased_at.slice(0, 7) === month);
  const totals = (data?.statements ?? []).reduce((acc, s) => ({ available: acc.available + s.available, carried: acc.carried + s.carried_over, pending: acc.pending + s.pending_settlement }), { available: 0, carried: 0, pending: 0 });

  return <div className="space-y-6">
    <Card>
      <CardContent className="flex flex-col gap-4 p-4 sm:p-5 lg:flex-row lg:items-end lg:justify-between">
        <div className="flex flex-wrap items-end gap-3">
          <label className="space-y-1.5 text-xs font-medium text-muted-foreground"><span>Luna raportului</span><Input type="month" value={month} onChange={(e) => setMonth(e.target.value)} /></label>
          <span className={cn("inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-medium", closed ? "bg-slate-500/10 text-slate-700 dark:text-slate-300" : "bg-emerald-500/10 text-emerald-700 dark:text-emerald-300")}>
            {closed ? <LockIcon className="h-3.5 w-3.5" /> : <CheckCircle2Icon className="h-3.5 w-3.5" />}
            {closed ? `Închisă${data?.period.closed_at ? ` la ${new Date(data.period.closed_at).toLocaleDateString("ro-MD")}` : ""}` : "Deschisă"}
          </span>
        </div>
        <div className="grid gap-2 sm:grid-cols-3 sm:gap-6 sm:text-right">
          <div className="flex items-baseline justify-between gap-3 sm:block"><p className="text-xs text-muted-foreground">Disponibil pentru plată</p><p className="text-lg font-semibold tabular-nums text-emerald-700 dark:text-emerald-400">{money(totals.available)}</p></div>
          <div className="flex items-baseline justify-between gap-3 sm:block"><p className="text-xs text-muted-foreground">Reportat</p><p className="text-lg font-semibold tabular-nums">{money(totals.carried)}</p></div>
          <div className="flex items-baseline justify-between gap-3 sm:block"><p className="text-xs text-muted-foreground">În curs de decontare</p><p className="text-lg font-semibold tabular-nums">{money(totals.pending)}</p></div>
        </div>
        {canManage && !closed ? <Button onClick={() => void closeMonth()} disabled={busy || monthUnvalidated.length > 0} title={monthUnvalidated.length > 0 ? "Există vânzări nevalidate în lună" : undefined}>
          {busy ? <LoaderCircleIcon className="h-4 w-4 animate-spin" /> : <LockIcon className="h-4 w-4" />}Închide luna
        </Button> : null}
      </CardContent>
    </Card>

    {monthUnvalidated.length > 0 || (canManage && unvalidated.length > 0) ? <Card className="border-amber-300 dark:border-amber-900">
      <CardHeader><CardTitle className="flex items-center gap-2 text-amber-800 dark:text-amber-300"><AlertTriangleIcon className="h-4 w-4" />Vânzări nevalidate ({unvalidated.length})</CardTitle>
        <CardDescription>Lipsesc date fiscale sau contractul: aceste vânzări nu se calculează, nu se plătesc și blochează închiderea lunii. Se recalculează automat după completare.</CardDescription></CardHeader>
      <CardContent className="p-0"><Table><TableHeader><TableRow><TableHead>Data</TableHead><TableHead>Film</TableHead><TableHead className="text-right">Preț</TableHead><TableHead>Titular · motiv</TableHead></TableRow></TableHeader>
        <TableBody>{unvalidated.slice(0, 50).map((item) => <TableRow key={item.id}><TableCell className="text-xs">{new Date(item.purchased_at).toLocaleDateString("ro-MD")}</TableCell><TableCell>{item.film}</TableCell><TableCell className="text-right tabular-nums">{money(item.gross_amount)}</TableCell>
          <TableCell className="text-xs">{item.holders.length ? item.holders.map((h) => `${h.name} · ${h.reason_label ?? h.reason}`).join("; ") : "Fără contract activ"}</TableCell></TableRow>)}</TableBody></Table></CardContent>
    </Card> : null}

    <Card>
      <CardHeader><CardTitle>Situația decontărilor · {monthLabel(month)}</CardTitle>
        <CardDescription>Disponibil = sold precedent + suma de achitat a lunii − plăți − sume în curs de decontare, dacă depășește pragul (sau contractul a încetat). Reportat = total acumulat − plățile executate pentru lună: până la plată, suma rămâne în sold.</CardDescription></CardHeader>
      <CardContent className="p-0">
        {loading ? <div className="flex h-32 items-center justify-center"><LoaderCircleIcon className="h-5 w-5 animate-spin text-muted-foreground" /></div> :
        <><StatementList statements={data?.statements ?? []} canManage={canManage} onPay={setPayoutFor} onToggleDocument={toggleDocument} onRemovePayout={removePayout} /><div className="hidden overflow-x-auto md:block"><Table><TableHeader><TableRow>
          <TableHead>Titular</TableHead><TableHead className="text-right">Sold precedent</TableHead><TableHead className="text-right">Net lună</TableHead>
          <TableHead className="text-right">Plăți în lună</TableHead><TableHead className="text-right">În curs</TableHead><TableHead className="text-right">Prag</TableHead>
          <TableHead className="text-right">Disponibil</TableHead><TableHead className="text-right">Rest de plată</TableHead><TableHead className="text-right">Reportat</TableHead><TableHead>Plată pentru lună</TableHead>
        </TableRow></TableHeader><TableBody>
          {(data?.statements ?? []).map((s) => <TableRow key={s.holder.id}>
            <TableCell><p className="font-medium">{s.holder.name}</p><p className="font-mono text-[11px] text-muted-foreground">{s.holder.code}</p>
              {s.unvalidated_sales > 0 ? <p className="text-[11px] text-amber-700">{s.unvalidated_sales} vânzări nevalidate — plata blocată</p> : s.contract_ended ? <p className="text-[11px] text-muted-foreground">contract încetat — se plătește tot</p> : s.below_minimum ? <p className="text-[11px] text-muted-foreground">sub prag — se reportează</p> : null}</TableCell>
            <TableCell className="text-right tabular-nums">{money(s.previous_balance)}</TableCell>
            <TableCell className="text-right tabular-nums">{money(s.current_net)}{s.current_adjustments ? <p className="text-[11px] text-muted-foreground">din care regularizări {money(s.current_adjustments)}</p> : null}</TableCell>
            <TableCell className="text-right tabular-nums">{money(-s.paid_in_month)}</TableCell>
            <TableCell className="text-right tabular-nums">{money(s.pending_settlement)}</TableCell>
            <TableCell className="text-right tabular-nums text-muted-foreground">{money(s.min_payout)}</TableCell>
            <TableCell className="text-right font-semibold tabular-nums text-emerald-700 dark:text-emerald-400">{money(s.available)}</TableCell>
            <TableCell className="text-right tabular-nums">{money(s.remaining_to_pay)}</TableCell>
            <TableCell className="text-right tabular-nums">{money(s.carried_over)}{s.remaining_to_pay > 0 ? <p className="text-[11px] text-muted-foreground">după plată {money(s.carried_over_after_payment)}</p> : null}</TableCell>
            <TableCell className="min-w-[220px] text-xs">
              {s.payouts.map((p) => <div key={p.id} className="mb-1 flex items-center gap-2">
                <span className="tabular-nums">{money(p.amount)} · {new Date(p.paid_at).toLocaleDateString("ro-MD")}</span>
                {canManage ? <label className="flex items-center gap-1"><input type="checkbox" checked={p.fiscal_document_received} onChange={(e) => void toggleDocument(p.id, e.target.checked)} />factură primită</label>
                  : <span>{p.fiscal_document_received ? "factură primită" : "factură în așteptare"}</span>}
                {canManage ? <button type="button" className="text-muted-foreground hover:text-rose-600" onClick={() => void removePayout(p.id)}><Trash2Icon className="h-3.5 w-3.5" /></button> : null}
              </div>)}
              {canManage && s.available > 0 ? <Button size="sm" variant="outline" onClick={() => setPayoutFor(s)}><BanknoteIcon className="h-3.5 w-3.5" />Marchează plătit</Button> : null}
            </TableCell>
          </TableRow>)}
          {data && data.statements.length === 0 ? <TableRow><TableCell colSpan={9} className="h-24 text-center text-muted-foreground">Niciun titular.</TableCell></TableRow> : null}
        </TableBody></Table></div></>}
      </CardContent>
    </Card>

    {data && data.adjustments.length > 0 ? <Card>
      <CardHeader><CardTitle>Regularizări raportate în {monthLabel(month)}</CardTitle><CardDescription>Corecții ale unor luni deja închise (ex. retur după închidere). Luna originală rămâne neschimbată.</CardDescription></CardHeader>
      <CardContent className="p-0"><Table><TableHeader><TableRow><TableHead>Film</TableHead><TableHead>Luna corectată</TableHead><TableHead>Motiv</TableHead><TableHead className="text-right">Efect asupra sumei nete</TableHead></TableRow></TableHeader>
        <TableBody>{data.adjustments.map((a) => <TableRow key={a.id}><TableCell>{a.content_title ?? "—"}</TableCell><TableCell>{a.original_month ?? "—"}</TableCell><TableCell className="text-xs">{a.reason ?? a.kind}</TableCell><TableCell className="text-right tabular-nums">{money(a.net_amount)}</TableCell></TableRow>)}</TableBody></Table></CardContent>
    </Card> : null}

    {canManage ? <AppleSettlements onDone={load} onError={onError} /> : null}

    <PayoutDialog statement={payoutFor} month={month} onClose={() => setPayoutFor(null)} onSaved={async () => { setPayoutFor(null); await load(); }} onError={onError} />
  </div>;
}

/** Phone layout of the settlement statement: one card per holder instead of a 10-column table. */
function StatementList({ statements, canManage, onPay, onToggleDocument, onRemovePayout }: { statements: Statement[]; canManage: boolean; onPay: (statement: Statement) => void; onToggleDocument: (id: number, received: boolean) => Promise<void>; onRemovePayout: (id: number) => Promise<void> }) {
  const row = (label: string, value: React.ReactNode, strong = false) => <div className="flex items-baseline justify-between gap-3 py-1"><dt className="text-xs text-muted-foreground">{label}</dt><dd className={cn("text-right text-sm tabular-nums", strong && "font-semibold text-emerald-700 dark:text-emerald-400")}>{value}</dd></div>;
  return <ul className="divide-y border-t md:hidden">
    {statements.map((s) => <li key={s.holder.id} className="px-4 py-4">
      <p className="font-medium">{s.holder.name}</p><p className="font-mono text-[11px] text-muted-foreground">{s.holder.code}</p>
      {s.unvalidated_sales > 0 ? <p className="text-[11px] text-amber-700">{s.unvalidated_sales} vânzări nevalidate — plata blocată</p> : s.contract_ended ? <p className="text-[11px] text-muted-foreground">contract încetat — se plătește tot</p> : s.below_minimum ? <p className="text-[11px] text-muted-foreground">sub prag — se reportează</p> : null}
      <dl className="mt-2 divide-y divide-dashed">
        {row("Disponibil", money(s.available), true)}
        {row("Sold precedent", money(s.previous_balance))}
        {row("Net lună", <>{money(s.current_net)}{s.current_adjustments ? <span className="block text-[11px] text-muted-foreground">din care regularizări {money(s.current_adjustments)}</span> : null}</>)}
        {row("Plăți în lună", money(-s.paid_in_month))}
        {row("În curs", money(s.pending_settlement))}
        {row("Prag", money(s.min_payout))}
        {row("Rest de plată", money(s.remaining_to_pay))}
        {row("Reportat", <>{money(s.carried_over)}{s.remaining_to_pay > 0 ? <span className="block text-[11px] text-muted-foreground">după plată {money(s.carried_over_after_payment)}</span> : null}</>)}
      </dl>
      {s.payouts.length > 0 || (canManage && s.available > 0) ? <div className="mt-3 space-y-2 rounded-lg bg-muted/30 p-3 text-xs">
        <p className="font-medium text-muted-foreground">Plată pentru lună</p>
        {s.payouts.map((p) => <div key={p.id} className="flex flex-wrap items-center gap-x-3 gap-y-1">
          <span className="tabular-nums">{money(p.amount)} · {new Date(p.paid_at).toLocaleDateString("ro-MD")}</span>
          {canManage ? <label className="flex items-center gap-1.5 py-1"><input type="checkbox" className="h-4 w-4" checked={p.fiscal_document_received} onChange={(e) => void onToggleDocument(p.id, e.target.checked)} />factură primită</label>
            : <span>{p.fiscal_document_received ? "factură primită" : "factură în așteptare"}</span>}
          {canManage ? <button type="button" className="ml-auto p-1 text-muted-foreground hover:text-rose-600" aria-label="Șterge plata" onClick={() => void onRemovePayout(p.id)}><Trash2Icon className="h-4 w-4" /></button> : null}
        </div>)}
        {canManage && s.available > 0 ? <Button size="sm" variant="outline" className="w-full" onClick={() => onPay(s)}><BanknoteIcon className="h-3.5 w-3.5" />Marchează plătit</Button> : null}
      </div> : null}
    </li>)}
    {statements.length === 0 ? <li className="px-4 py-10 text-center text-sm text-muted-foreground">Niciun titular.</li> : null}
  </ul>;
}

function PayoutDialog({ statement, month, onClose, onSaved, onError }: { statement: Statement | null; month: string; onClose: () => void; onSaved: () => Promise<void>; onError: (message: string | null) => void }) {
  const [form, setForm] = React.useState({ amount: "", paid_at: "", reference: "", fiscal_document_received: false, fiscal_document_reference: "" });
  const [saving, setSaving] = React.useState(false);
  React.useEffect(() => {
    if (statement) setForm({ amount: String(statement.available), paid_at: new Date().toISOString().slice(0, 10), reference: "", fiscal_document_received: false, fiscal_document_reference: "" });
  }, [statement]);
  const save = async () => {
    if (!statement) return;
    setSaving(true); onError(null);
    try {
      await adminApi.createHolderPayout({ content_creator_id: statement.holder.id, month, amount: Number(form.amount), paid_at: form.paid_at, reference: form.reference || null, fiscal_document_received: form.fiscal_document_received, fiscal_document_reference: form.fiscal_document_reference || null });
      await onSaved();
    } catch (error) { onError(error instanceof Error ? error.message : "Plata nu a putut fi salvată."); }
    finally { setSaving(false); }
  };
  return <Modal isOpen={statement !== null} onClose={onClose} title={`Plată către ${statement?.holder.name ?? ""}`} footer={<><Button variant="outline" onClick={onClose} disabled={saving}>Anulează</Button><Button onClick={() => void save()} disabled={saving || !form.amount || !form.paid_at}>{saving ? <LoaderCircleIcon className="h-4 w-4 animate-spin" /> : <CheckCircle2Icon className="h-4 w-4" />}Salvează plata</Button></>}>
    <div className="space-y-4">
      <p className="text-xs leading-5 text-muted-foreground">Înregistrează transferul făcut deja din bancă. Suma scade din soldul titularului; disponibil pentru {monthLabel(month)}: {money(statement?.available ?? 0)}.</p>
      <div className="grid gap-4 sm:grid-cols-2">
        <label className="space-y-1.5 text-xs font-medium text-muted-foreground"><span>Suma (MDL)</span><Input type="number" min="0.01" step="0.01" value={form.amount} onChange={(e) => setForm({ ...form, amount: e.target.value })} /></label>
        <label className="space-y-1.5 text-xs font-medium text-muted-foreground"><span>Data plății</span><Input type="date" value={form.paid_at} onChange={(e) => setForm({ ...form, paid_at: e.target.value })} /></label>
      </div>
      <label className="block space-y-1.5 text-xs font-medium text-muted-foreground"><span>Referința plății (ordin de plată)</span><Input value={form.reference} onChange={(e) => setForm({ ...form, reference: e.target.value })} /></label>
      <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={form.fiscal_document_received} onChange={(e) => setForm({ ...form, fiscal_document_received: e.target.checked })} />Factura / actul titularului a fost primit</label>
      {form.fiscal_document_received ? <label className="block space-y-1.5 text-xs font-medium text-muted-foreground"><span>Număr factură / act</span><Input value={form.fiscal_document_reference} onChange={(e) => setForm({ ...form, fiscal_document_reference: e.target.value })} /></label> : null}
    </div>
  </Modal>;
}

type AppleImport = { id: number; month: string; file_name: string | null; partner_currency: string | null; partner_share_total: number; received_mdl: number; effective_rate: number; matched_lots: number; revalued_sales: number; regularised_sales: number; created_at: string };

/** Apple's monthly financial report → the effective App Store commission instead of the estimate. */
function AppleSettlements({ onDone, onError }: { onDone: () => Promise<void>; onError: (message: string | null) => void }) {
  const [items, setItems] = React.useState<AppleImport[]>([]);
  const [month, setMonth] = React.useState(previousMonth());
  const [received, setReceived] = React.useState("");
  const [file, setFile] = React.useState<File | null>(null);
  const [busy, setBusy] = React.useState(false);
  const [result, setResult] = React.useState<string | null>(null);
  const load = React.useCallback(async () => {
    try { setItems((await adminApi.getAppleSettlements<{ items: AppleImport[] }>()).items); } catch { /* listed only for managers */ }
  }, []);
  React.useEffect(() => { void load(); }, [load]);
  const submit = async () => {
    if (!file) return;
    setBusy(true); onError(null); setResult(null);
    try {
      const form = new FormData();
      form.append("file", file); form.append("month", month); form.append("received_mdl", received);
      const response = await adminApi.importAppleSettlement(form);
      setResult(`${response.import.matched_lots} pachete găsite · ${response.import.revalued_sales} vânzări recalculate · ${response.import.regularised_sales} regularizate (luni închise).`);
      setFile(null); setReceived("");
      await Promise.all([load(), onDone()]);
    } catch (error) { onError(error instanceof Error ? error.message : "Raportul Apple nu a putut fi importat."); }
    finally { setBusy(false); }
  };
  return <Card>
    <CardHeader><CardTitle>Decontare Apple (App Store)</CardTitle>
      <CardDescription>Încarcă raportul financiar lunar din App Store Connect (Payments and Financial Reports, fișier .txt) și suma în MDL intrată în bancă pentru el. Comisionul estimat se înlocuiește cu cel efectiv, iar sumele nu mai sunt „în curs de decontare”.</CardDescription></CardHeader>
    <CardContent className="space-y-4">
      <div className="grid gap-3 md:grid-cols-[160px_180px_1fr_auto] md:items-end">
        <label className="space-y-1.5 text-xs font-medium text-muted-foreground"><span>Luna raportului Apple</span><Input type="month" value={month} onChange={(e) => setMonth(e.target.value)} /></label>
        <label className="space-y-1.5 text-xs font-medium text-muted-foreground"><span>Suma primită în bancă (MDL)</span><Input type="number" min="0.01" step="0.01" value={received} onChange={(e) => setReceived(e.target.value)} /></label>
        <label className="space-y-1.5 text-xs font-medium text-muted-foreground"><span>Raport financiar Apple</span><Input type="file" accept=".txt,.tsv,.gz" onChange={(e) => setFile(e.target.files?.[0] ?? null)} /></label>
        <Button onClick={() => void submit()} disabled={busy || !file || !received}>{busy ? <LoaderCircleIcon className="h-4 w-4 animate-spin" /> : <CheckCircle2Icon className="h-4 w-4" />}Importă</Button>
      </div>
      {result ? <p className="text-xs text-emerald-700 dark:text-emerald-400">{result}</p> : null}
      {items.length > 0 ? <Table><TableHeader><TableRow><TableHead>Luna</TableHead><TableHead>Fișier</TableHead><TableHead className="text-right">Partea Apple</TableHead><TableHead className="text-right">Primit</TableHead><TableHead className="text-right">Curs efectiv</TableHead><TableHead className="text-right">Vânzări</TableHead></TableRow></TableHeader>
        <TableBody>{items.map((item) => <TableRow key={item.id}><TableCell>{item.month}</TableCell><TableCell className="text-xs">{item.file_name ?? "—"}</TableCell>
          <TableCell className="text-right tabular-nums">{item.partner_share_total.toFixed(2)} {item.partner_currency}</TableCell><TableCell className="text-right tabular-nums">{money(item.received_mdl)}</TableCell>
          <TableCell className="text-right tabular-nums">{item.effective_rate.toFixed(4)}</TableCell><TableCell className="text-right text-xs">{item.revalued_sales} recalc. · {item.regularised_sales} regul.</TableCell></TableRow>)}</TableBody></Table> : null}
    </CardContent>
  </Card>;
}
