/**
 * The holder report Excel on the client's recovery schema (spec §12–§13): the same 10 sheets as
 * DEMO-raport-titular-noiembrie-2026-v2-cu-formule.xlsx, filled with the period's data, on the v4
 * rule (one base without VAT for every titular, the titular's invoice VAT added on top):
 *   R = P · S = L − M − R · T = ROUND(S × Q; 2) · V = ROUND(T × U; 2) · W = IF(G = "DA"; V; 0)
 *   Z = T + V − Y · AA = S − T · AB = L − M − P − T − V + W
 * Every result is an Excel formula over the inputs (blue), so the client can check each cent; next
 * to them the "Valoare sistem" columns carry what the backend computed and flag any difference.
 * The prepared rows grow with the data, and the totals over "Calcul tranzacții" use whole columns,
 * so rows added below are counted too.
 */
import type { FinanceReportResponse, RecoveryHolder, RecoveryRow } from "./api";
import { triggerDownload } from "./adReport";
import { REPORT_ISSUER } from "./reportBranding";

/* eslint-disable @typescript-eslint/no-explicit-any -- exceljs cell values are loosely typed. */
type Ws = any;

const F = "Arial";
const NAVY = "FF17324D";
const BLUE = { name: F, color: { argb: "FF0000FF" } };
const BLACK = { name: F, color: { argb: "FF000000" } };
const GREEN = { name: F, color: { argb: "FF008000" }, bold: true };
const RED = { name: F, color: { argb: "FFC00000" } };
const BOLD = { name: F, bold: true };
const NOTE = { name: F, size: 9, color: { argb: "FF64748B" } };
const HDR = { name: F, bold: true, color: { argb: "FFFFFFFF" } };
const fill = (argb: string) => ({ type: "pattern", pattern: "solid", fgColor: { argb } });
const HDR_FILL = fill(NAVY);
const TOT_FILL = fill("FFF1F5F9");
const KEY_FILL = fill("FFE7F6EC");
const SEC_FILL = fill("FFE8EEF4");
const thin = { style: "thin", color: { argb: "FFCBD5E1" } };
const BOX = { top: thin, left: thin, bottom: thin, right: thin };
const MONEY = "#,##0.00;-#,##0.00;0.00";
const PCT = "0%";

const CALC = "'Calcul tranzacții'";
const PAR = "'Parametri fiscali'";
// Rows prepared for data entry: at least these, and always the data plus spare rows.
const HROWS_MIN = 30;  // holder rows in "Parametri fiscali"
const FROWS_MIN = 60;  // film rows
const CROWS_MIN = 200; // calculation rows
const SPARE = 20;

const VAT_STATUS: Record<string, string> = { payer: "Plătitor", non_payer: "Neplătitor", not_applicable: "Neaplicabil" };
const FOREIGN_REGIME: Record<string, string> = { export: "Export (TVA 0%)", domestic: "Ca în RM (TVA inclusă)", unvalidated: "Nevalidat până la verificare" };

function put(ws: Ws, ref: string, value: unknown, font: object = BLACK, numFmt?: string, extra: { fill?: object; align?: object; border?: boolean } = {}) {
  const cell = ws.getCell(ref);
  if (typeof value === "string" && value.startsWith("=")) cell.value = { formula: value.slice(1) };
  else cell.value = value ?? null;
  cell.font = font;
  if (numFmt) cell.numFmt = numFmt;
  if (extra.fill) cell.fill = extra.fill;
  if (extra.align) cell.alignment = extra.align;
  if (extra.border !== false) cell.border = BOX;
  return cell;
}
function header(ws: Ws, row: number, labels: string[], col = 1, height = 32) {
  labels.forEach((label, i) => {
    const cell = ws.getCell(row, col + i);
    cell.value = label; cell.font = HDR; cell.fill = HDR_FILL; cell.border = BOX;
    cell.alignment = { horizontal: "center", vertical: "middle", wrapText: true };
  });
  ws.getRow(row).height = height;
}
function title(ws: Ws, text: string, sub: string) {
  ws.getCell("A1").value = text; ws.getCell("A1").font = { name: F, bold: true, size: 16, color: { argb: NAVY } };
  ws.getCell("A2").value = sub; ws.getCell("A2").font = { name: F, italic: true, size: 9, color: { argb: "FF64748B" } };
}
function widths(ws: Ws, map: Record<string, number>) { Object.entries(map).forEach(([col, w]) => { ws.getColumn(col).width = w; }); }
function colLetter(n: number): string { let s = ""; while (n > 0) { const m = (n - 1) % 26; s = String.fromCharCode(65 + m) + s; n = Math.floor((n - 1) / 26); } return s; }
const date = (iso: string) => { const [y, m, d] = iso.slice(0, 10).split("-").map(Number); return new Date(Date.UTC(y, m - 1, d)); };

const holderCode = (h: { id: number; code: string | null }) => h.code ?? `T${String(h.id).padStart(4, "0")}`;
const filmCode = (contentId: number | null) => `F${String(contentId ?? 0).padStart(4, "0")}`;

export async function downloadHolderReportWorkbook(report: FinanceReportResponse): Promise<void> {
  const { buffer, fileName } = await buildHolderReportWorkbook(report);
  triggerDownload(new Blob([buffer], { type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" }), fileName);
}

export async function buildHolderReportWorkbook(report: FinanceReportResponse): Promise<{ buffer: ArrayBuffer; fileName: string }> {
  const recovery = report.recovery;
  if (!recovery) throw new Error("Raportul nu conține calculul pe schema de recuperare.");
  const ExcelJS = (await import("exceljs")).default;
  const wb = new ExcelJS.Workbook();
  wb.creator = "Filmoteca.md";
  wb.calcProperties.fullCalcOnLoad = true;

  const holders = [...recovery.holders].sort((a, b) => holderCode(a).localeCompare(holderCode(b)));
  const statementOf = (id: number) => recovery.settlements.find((s) => s.holder.id === id);
  const holderOfFilm = new Map<number, number>();
  recovery.rows.forEach((row) => { if (row.content_id != null && row.holder_id != null && !holderOfFilm.has(row.content_id)) holderOfFilm.set(row.content_id, row.holder_id); });
  const holderById = new Map(holders.map((h) => [h.id, h]));
  const rows: RecoveryRow[] = [...recovery.rows].sort((a, b) => (a.purchased_at ?? "").localeCompare(b.purchased_at ?? ""));
  const HROWS = Math.max(HROWS_MIN, holders.length + SPARE);
  const FROWS = Math.max(FROWS_MIN, recovery.films.length + SPARE);
  const CROWS = Math.max(CROWS_MIN, rows.length + 10 * SPARE);
  const C_LAST = 1 + CROWS;
  // Totals (SUMIFS / COUNTIFS / MINIFS) read whole columns: no limit on the number of transactions.
  const ccol = (letter: string) => `${CALC}!$${letter}:$${letter}`;
  // Array formulas (SUMPRODUCT) read the prepared rows only, to stay fast.
  const crng = (letter: string) => `${CALC}!$${letter}$2:$${letter}$${C_LAST}`;
  const OK = `${ccol("AC")},"OK"`;

  // =========================================================== Parametri fiscali
  const par = wb.addWorksheet("Parametri fiscali", { properties: { tabColor: { argb: "FF0000FF" } }, views: [{ showGridLines: false, state: "frozen", ySplit: 3 }] });
  title(par, "Parametri fiscali și comerciali", "Date de intrare (albastru) • se modifică aici, nu în formule • toate foile se recalculează automat");
  header(par, 3, ["Parametru general", "Valoare", "Sursă / observație"]);
  const general: Array<[string, unknown, string | undefined, string]> = [
    ["Cota TVA standard la vânzare (RM)", recovery.parameters.vat_rate, PCT, "Regula fiscală în vigoare în sistem; 0% pentru exportul de servicii."],
    ["Prag minim de plată implicit (MDL)", recovery.parameters.min_payout, MONEY, "Contract-cadru, art. 6.34. Se poate schimba per titular mai jos."],
    ["Bonus promoțional inclus în baza fiscală TVA (DA / NU)", recovery.parameters.bonus_in_vat_base ? "DA" : "NU", undefined, "DE VALIDAT (spec. §17.A). NU = TVA doar pe partea plătită cu bani."],
    ["Perioada raportată — de la", date(report.period.from), "dd.mm.yyyy", "Raport lunar (art. 6.27)."],
    ["Perioada raportată — până la", date(report.period.to), "dd.mm.yyyy", ""],
    ["Moneda raportului", report.summary.currency, undefined, `Motor de calcul ${recovery.parameters.calculation_version}: aceeași bază fără TVA pentru toți titularii; TVA facturii titularului se adaugă peste remunerație.`],
    ["Vânzări către țări străine (regim aplicat de sistem)", FOREIGN_REGIME[recovery.parameters.foreign_country_regime ?? "export"] ?? recovery.parameters.foreign_country_regime, undefined, "Un spectator din străinătate nu înseamnă automat export fără TVA: regimul se configurează în sistem și apare pe fiecare rând (coloana H)."],
    ["TVA vânzărilor App Store remisă de magazin (DA / NU)", recovery.parameters.store_remits_vat ? "DA" : "NU", undefined, "DA = magazinul a achitat deja TVA, inclusă în deducerea lui (M); nu se mai scade încă o dată (coloana AS din „Calcul tranzacții”)."],
  ];
  general.forEach(([label, value, fmt, note], i) => {
    const r = 4 + i;
    put(par, `A${r}`, label, BOLD); put(par, `B${r}`, value, BLUE, fmt); put(par, `C${r}`, note, NOTE, undefined, { align: { wrapText: true, vertical: "top" } });
  });
  const [P_VAT, P_MIN, P_BONUS, P_FROM, P_TO, P_CUR] = [4, 5, 6, 7, 8, 9].map((r) => `${PAR}!$B$${r}`);
  par.getCell("B6").dataValidation = { type: "list", allowBlank: true, formulae: ['"DA,NU"'] };

  const H0 = 13;
  par.getCell(`A${H0 - 1}`).value = "Titulari — date fiscale (spec. §4)"; par.getCell(`A${H0 - 1}`).font = { name: F, bold: true, size: 12, color: { argb: NAVY } };
  header(par, H0, ["Titular ID", "Denumire titular", "Tip persoană\n(PF / PJ)", "Rezidență fiscală\n(RM / altă țară)", "Statut TVA\n(Plătitor / Neplătitor / Neaplicabil)", "Cota TVA factură titular",
    "TVA deductibilă pentru agregator\n(DA / NU)", "Cota impozit reținut la sursă", "IDNO / IDNP", "IBAN", "Prag minim de plată (MDL)", "Data aplicării statutului fiscal",
    "Sold reportat din perioadele precedente (MDL)", "Plăți efectuate în perioadă (MDL)", "Contract încetat\n(DA / NU)",
    "Plăți executate pentru această lună, după închiderea ei (MDL)"], 1, 58);
  const H_FIRST = H0 + 1, H_LAST = H0 + HROWS;
  for (let i = 0; i < HROWS; i++) {
    const r = H_FIRST + i;
    const h: RecoveryHolder | undefined = holders[i];
    const st = h ? statementOf(h.id) : undefined;
    const values: unknown[] = h ? [
      holderCode(h), h.name, h.person_type, h.tax_residency ? (h.tax_residency.toUpperCase() === "MD" ? "RM" : h.tax_residency.toUpperCase()) : null,
      h.vat_status ? VAT_STATUS[h.vat_status] : null, h.vat_status === "payer" ? h.invoice_vat_rate / 100 : 0,
      h.vat_status === "payer" ? (h.vat_deductible == null ? null : h.vat_deductible ? "DA" : "NU") : (h.vat_status ? "NU" : null),
      h.withholding_rate / 100, h.tax_identifier, h.iban, h.min_payout, h.fiscal_effective_from ? date(h.fiscal_effective_from) : null,
      st?.previous_balance ?? 0, st?.paid_in_month ?? 0, st?.contract_ended ? "DA" : "NU", st?.paid_for_month ?? 0,
    ] : Array(16).fill(null);
    values.forEach((v, j) => put(par, `${colLetter(j + 1)}${r}`, v, BLUE, ({ 5: PCT, 7: PCT, 10: MONEY, 11: "dd.mm.yyyy", 12: MONEY, 13: MONEY, 15: MONEY } as Record<number, string>)[j]));
  }
  const hcol = (letter: string) => `${PAR}!$${letter}$${H_FIRST}:$${letter}$${H_LAST}`;
  const H_ID = hcol("A");
  [["C", '"PF,PJ"'], ["E", '"Plătitor,Neplătitor,Neaplicabil"'], ["G", '"DA,NU"'], ["O", '"DA,NU"']].forEach(([col, list]) => {
    for (let r = H_FIRST; r <= H_LAST; r++) par.getCell(`${col}${r}`).dataValidation = { type: "list", allowBlank: true, formulae: [list] };
  });

  const C0 = H_LAST + 4;
  par.getCell(`A${C0 - 1}`).value = "Filme și contracte (spec. §5) — cota agregatorului = 100% − cota titularului";
  par.getCell(`A${C0 - 1}`).font = { name: F, bold: true, size: 12, color: { argb: NAVY } };
  header(par, C0, ["Film ID", "Titlul filmului", "Titular ID", "Contract ID", "Cota titularului", "Cota agregatorului", "În vigoare de la", "Expiră la", "Modele de exploatare autorizate"], 1, 40);
  const F_FIRST = C0 + 1, F_LAST = C0 + FROWS;
  recovery.films.slice(0, FROWS).forEach((film, i) => {
    const r = F_FIRST + i;
    const holderId = holderOfFilm.get(film.content_id);
    const holder = holderId != null ? holderById.get(holderId) : undefined;
    const contract = rows.find((row) => row.content_id === film.content_id && (row.contract_code || row.contract_reference))?.contract_code
      ?? rows.find((row) => row.content_id === film.content_id && row.contract_reference)?.contract_reference ?? null;
    put(par, `A${r}`, filmCode(film.content_id), BLUE); put(par, `B${r}`, film.title, BLUE);
    put(par, `C${r}`, holder ? holderCode(holder) : null, BLUE); put(par, `D${r}`, contract, BLUE);
    put(par, `E${r}`, film.share_percents.length ? film.share_percents[0] / 100 : null, BLUE, PCT);
  });
  for (let r = F_FIRST; r <= F_LAST; r++) {
    put(par, `F${r}`, `=IF(E${r}="","",1-E${r})`, BLACK, PCT);
    ["G", "H", "I"].forEach((c) => { if (!par.getCell(`${c}${r}`).value) put(par, `${c}${r}`, null, BLUE, c === "I" ? undefined : "dd.mm.yyyy"); });
    ["A", "B", "C", "D", "E"].forEach((c) => { if (par.getCell(`${c}${r}`).value == null) put(par, `${c}${r}`, null, BLUE, c === "E" ? PCT : undefined); });
  }
  const fcol = (letter: string) => `${PAR}!$${letter}$${F_FIRST}:$${letter}$${F_LAST}`;
  par.getCell(`A${F_LAST + 2}`).value = "Statutul fiscal nu se deduce: un câmp gol → calcul NEVALIDAT. Titularii nerezidenți (≠ RM) sunt NEVALIDAȚI până la validarea regimului (§17.E). Statutul TVA nu schimbă remunerația: decide doar dacă se adaugă TVA pe factura titularului.";
  par.getCell(`A${F_LAST + 2}`).font = NOTE;
  // Fiscal and contract versions in force during the period: each calculation row looks its data up
  // by the version of its date (columns AW / AX), so a change inside the period never moves old rows.
  const fiscalVersions = recovery.fiscal_versions ?? [];
  const contractVersions = recovery.contract_versions ?? [];
  const VROWS = Math.max(10, fiscalVersions.length + SPARE);
  const KROWS = Math.max(10, contractVersions.length + SPARE);
  const V0 = F_LAST + 5;
  par.getCell(`A${V0 - 1}`).value = "Versiuni ale statutului fiscal aplicate în perioadă (istoric, cu dată de intrare în vigoare)";
  par.getCell(`A${V0 - 1}`).font = { name: F, bold: true, size: 12, color: { argb: NAVY } };
  header(par, V0, ["Versiune fiscală", "Titular ID", "În vigoare de la", "Până la", "Tip persoană\n(PF / PJ)", "Rezidență fiscală", "Statut TVA", "Cota TVA factură titular", "TVA deductibilă\n(DA / NU)", "Cota impozit reținut"], 1, 40);
  const V_FIRST = V0 + 1, V_LAST = V0 + VROWS;
  for (let i = 0; i < VROWS; i++) {
    const v = fiscalVersions[i];
    const holder = v ? holderById.get(v.holder_id) : undefined;
    const values: unknown[] = v ? [
      v.key, holder ? holderCode(holder) : `T${String(v.holder_id).padStart(4, "0")}`, v.effective_from ? date(v.effective_from) : null, v.effective_until ? date(v.effective_until) : null,
      v.person_type, v.tax_residency ? (v.tax_residency.toUpperCase() === "MD" ? "RM" : v.tax_residency.toUpperCase()) : null,
      v.vat_status ? VAT_STATUS[v.vat_status] : null, v.invoice_vat_rate,
      v.vat_status === "payer" ? (v.vat_deductible == null ? null : v.vat_deductible ? "DA" : "NU") : (v.vat_status ? "NU" : null), v.withholding_rate,
    ] : Array(10).fill(null);
    values.forEach((value, j) => put(par, `${colLetter(j + 1)}${V_FIRST + i}`, value, BLUE, ({ 2: "dd.mm.yyyy", 3: "dd.mm.yyyy", 7: PCT, 9: PCT } as Record<number, string>)[j]));
  }
  const vcol = (letter: string) => `${PAR}!$${letter}$${V_FIRST}:$${letter}$${V_LAST}`;

  const K0 = V_LAST + 4;
  par.getCell(`A${K0 - 1}`).value = "Versiuni ale contractelor aplicate în perioadă (procentul contractual, cu dată de intrare în vigoare)";
  par.getCell(`A${K0 - 1}`).font = { name: F, bold: true, size: 12, color: { argb: NAVY } };
  header(par, K0, ["Versiune contract", "Contract ID", "Titular ID", "Film ID", "Cota titularului", "În vigoare de la", "Până la", "Referința contractului semnat"], 1, 40);
  const K_FIRST = K0 + 1, K_LAST = K0 + KROWS;
  for (let i = 0; i < KROWS; i++) {
    const v = contractVersions[i];
    const holder = v ? holderById.get(v.holder_id) : undefined;
    const values: unknown[] = v ? [
      v.key, v.code, holder ? holderCode(holder) : `T${String(v.holder_id).padStart(4, "0")}`, filmCode(v.content_id), v.share,
      v.effective_from ? date(v.effective_from) : null, v.effective_until ? date(v.effective_until) : null, v.contract_reference,
    ] : Array(8).fill(null);
    values.forEach((value, j) => put(par, `${colLetter(j + 1)}${K_FIRST + i}`, value, BLUE, ({ 4: PCT, 5: "dd.mm.yyyy", 6: "dd.mm.yyyy" } as Record<number, string>)[j]));
  }
  const kcol = (letter: string) => `${PAR}!$${letter}$${K_FIRST}:$${letter}$${K_LAST}`;
  par.getCell(`A${K_LAST + 2}`).value = "Tranzacțiile și rapoartele închise nu se recalculează retroactiv: o schimbare de statut sau de procent intră în vigoare de la data ei; corecțiile pentru lunile închise se fac prin regularizări documentate.";
  par.getCell(`A${K_LAST + 2}`).font = NOTE;
  widths(par, { A: 44, B: 24, C: 16, D: 16, E: 22, F: 14, G: 20, H: 14, I: 30, J: 28, K: 14, L: 14, M: 18, N: 14, O: 12, P: 18 });

  // =========================================================== Calcul tranzacții
  const calc = wb.addWorksheet("Calcul tranzacții", { properties: { tabColor: { argb: NAVY } }, views: [{ showGridLines: false, state: "frozen", xSplit: 3, ySplit: 1 }] });
  const cols: Array<[string, string]> = [
    ["A", "Transaction ID"], ["B", "Film ID"], ["C", "Titular ID"], ["D", "Tip titular"], ["E", "Rezidență fiscală"], ["F", "Plătitor TVA"],
    ["G", "TVA deductibilă permisă"], ["H", "Regim vânzare"], ["I", "Preț tranzacție (P)"], ["J", "Bonus promoțional (B)"], ["K", "Rambursare monetară (R)"],
    ["L", "Valoare monetară netă (V)"], ["M", "Deduceri comerciale admise (D)"], ["N", "Bază brută fiscală TVA (BF)"], ["O", "Cota TVA vânzare"],
    ["P", "TVA colectată din vânzare (TVAc)"], ["Q", "Cota titularului (CT)"], ["R", "TVA colectată exclusă din BR (= TVAc, toți titularii)"], ["S", "Baza de repartizare (BR)"],
    ["T", "Remunerația titularului fără TVA (RT)"], ["U", "Cota TVA factură titular"], ["V", "TVA factură titular, adăugată (TVAt)"], ["W", "TVA deductibilă (TVAd)"],
    ["X", "Cota impozit reținut"], ["Y", "Impozit reținut (IR)"], ["Z", "Total de achitat titularului (RT + TVAt − IR)"], ["AA", "Partea contractuală agregator (RA)"],
    ["AB", "Rezultat agregator înainte de cheltuieli"], ["AC", "Validare calcul"], ["AD", "Data și ora tranzacției"], ["AE", "Titlul filmului"],
    ["AF", "Contract ID"], ["AG", "Canal de plată"], ["AH", "Statut decontare"], ["AI", "Statut tranzacție"], ["AJ", "Spectator (pseudonim)"],
    ["AK", "Comision efectiv magazin aplicații"], ["AL", "Cost efectiv conversie valutară"], ["AM", "Alte deduceri admise"], ["AN", "Ofertă / calitate"],
    ["AO", "BR — valoare sistem"], ["AP", "De achitat — valoare sistem"], ["AQ", "Verificare sistem ↔ Excel"],
    ["AR", "Total factură titular (RT + TVAt)"], ["AS", "Bază cu TVA remisă de magazin (App Store)"],
    ["AT", "Tip acces"], ["AU", "Durată acces"], ["AV", "Calitate"],
    ["AW", "Versiune fiscală (statutul în vigoare la data vânzării)"], ["AX", "Versiune contract (procentul în vigoare la data vânzării)"],
    ["AY", "Cota TVA aplicată vânzării (în vigoare la data ei)"],
  ];
  header(calc, 1, cols.map((c) => c[1]), 1, 58);
  // The titular's data: from the fiscal version of the row (AW) when given, else the titular's row.
  const lk = (letter: string, r: number, versionLetter?: string) => {
    const m = `MATCH($C${r},${H_ID},0)`;
    const byHolder = `IF($C${r}="","",IF(INDEX(${hcol(letter)},${m})="","",INDEX(${hcol(letter)},${m})))`;
    if (!versionLetter) return `=${byHolder}`;
    const vm = `MATCH($AW${r},${vcol("A")},0)`;
    return `=IF($AW${r}="",${byHolder},IF(INDEX(${vcol(versionLetter)},${vm})="","",INDEX(${vcol(versionLetter)},${vm})))`;
  };
  const money = new Set(["I", "J", "K", "L", "M", "N", "P", "R", "S", "T", "V", "W", "Y", "Z", "AA", "AB", "AK", "AL", "AM", "AO", "AP", "AR", "AS"]);
  const pct = new Set(["O", "Q", "U", "X", "AY"]);
  for (let i = 0; i < CROWS; i++) {
    const r = 2 + i;
    const d = rows[i];
    const fm = `MATCH($B${r},${fcol("A")},0)`;
    const hm = `MATCH($C${r},${H_ID},0)`;
    const vm = `MATCH($AW${r},${vcol("A")},0)`;
    const km = `MATCH($AX${r},${kcol("A")},0)`;
    const formulas: Record<string, string> = {
      C: `=IF($AX${r}<>"",INDEX(${kcol("C")},${km}),IF($B${r}="","",INDEX(${fcol("C")},${fm})))`,
      D: lk("C", r, "E"), E: lk("D", r, "F"),
      F: `=IF($C${r}="","",IF($AW${r}<>"",IF(INDEX(${vcol("G")},${vm})="","",IF(INDEX(${vcol("G")},${vm})="Plătitor","DA","NU")),IF(INDEX(${hcol("E")},${hm})="","",IF(INDEX(${hcol("E")},${hm})="Plătitor","DA","NU"))))`,
      G: lk("G", r, "I"),
      L: `=I${r}-J${r}-K${r}`, M: `=AK${r}+AL${r}+AM${r}`,
      N: `=I${r}-K${r}-IF(${P_BONUS}="DA",0,J${r})`,
      O: `=IF(H${r}="RM",IF(AY${r}="",${P_VAT},AY${r}),IF(H${r}="EXPORT",0,""))`,
      // VAT is collected on the base whose VAT the store does not remit itself (AS: App Store, only when so configured).
      P: `=ROUND((N${r}-N(AS${r}))*O${r}/(1+O${r}),2)`,
      Q: `=IF($AX${r}<>"",INDEX(${kcol("E")},${km}),IF($B${r}="","",INDEX(${fcol("E")},${fm})))`,
      // v4: the same base for every titular — the VAT collected is always left out, whatever the titular's VAT status.
      R: `=P${r}`,
      S: `=L${r}-M${r}-R${r}`, T: `=ROUND(S${r}*Q${r},2)`,
      U: `=IF($C${r}="","",IF($AW${r}<>"",N(INDEX(${vcol("H")},${vm})),N(INDEX(${hcol("F")},${hm}))))`,
      // The titular's invoice VAT is added on top of the remuneration (never extracted from it).
      V: `=ROUND(T${r}*U${r},2)`, W: `=IF(G${r}="DA",V${r},0)`,
      X: `=IF($C${r}="","",IF($AW${r}<>"",N(INDEX(${vcol("J")},${vm})),N(INDEX(${hcol("H")},${hm}))))`,
      Y: `=ROUND(T${r}*X${r},2)`, Z: `=T${r}+V${r}-Y${r}`, AA: `=S${r}-T${r}`, AB: `=L${r}-M${r}-P${r}-T${r}-V${r}+W${r}`,
      AR: `=IF($A${r}="","",T${r}+V${r})`,
      AC: `=IF($A${r}="","",IF(OR(C${r}="",D${r}="",E${r}="",F${r}="",G${r}="",Q${r}=""),"NEVALIDAT: date fiscale lipsă",`
        + `IF(E${r}<>"RM","NEVALIDAT: titular nerezident",IF(AND(F${r}="DA",INDEX(${hcol("F")},${hm})=""),"NEVALIDAT: cota TVA factură lipsă",`
        + `IF(AND(D${r}="PF",F${r}="DA"),"NEVALIDAT: regim neacoperit (PF plătitor TVA)",IF(AND(G${r}="DA",F${r}<>"DA"),"NEVALIDAT: TVA deductibilă fără statut de plătitor",`
        + `IF(AND(H${r}<>"RM",H${r}<>"EXPORT"),"NEVALIDAT: regim vânzare lipsă",IF(L${r}<0,"NEVALIDAT: bonus + rambursare > preț","OK"))))))))`,
      AE: `=IF($B${r}="","",INDEX(${fcol("B")},${fm}))`,
      AF: `=IF($AX${r}<>"",INDEX(${kcol("B")},${km}),IF($B${r}="","",INDEX(${fcol("D")},${fm})))`,
      AQ: `=IF($A${r}="","",IF($AC${r}<>"OK","—",IF(AND(ROUND(S${r}-AO${r},2)=0,ROUND(Z${r}-AP${r},2)=0),"OK","DIFERENȚĂ")))`,
    };
    if (!d) {
      ["C", "D", "E", "F", "G", "Q", "U", "X", "AC", "AE", "AF"].forEach((c) => put(calc, `${c}${r}`, formulas[c], BLACK, pct.has(c) ? PCT : undefined));
      continue;
    }
    const inputs: Record<string, unknown> = {
      A: d.transaction_id, B: filmCode(d.content_id), H: d.regime, AD: d.purchased_at ? new Date(d.purchased_at) : null,
      I: d.price, J: d.bonus, K: d.refund, AG: d.channel, AH: d.settlement === "pending" ? "În curs de decontare" : "Decontat",
      AI: d.status === "returned" ? "Returnată" : "Finalizată", AJ: d.viewer, AK: d.store_commission, AL: d.fx_cost, AM: d.other_deductions,
      AN: d.access_label ?? ([d.offer, d.quality].filter(Boolean).join(" · ") || null), AO: d.distribution_base, AP: d.net, AS: d.store_vat_base ?? 0,
      AT: d.access_type ?? null, AU: d.access_duration ?? null, AV: d.quality,
      AW: d.fiscal_version_key ?? null, AX: d.contract_version_key ?? null, AY: d.regime === "RM" ? d.vat_rate : null,
    };
    cols.forEach(([col]) => {
      const ref = `${col}${r}`;
      const fmt = col === "AD" ? "dd.mm.yyyy hh:mm" : money.has(col) ? MONEY : pct.has(col) ? PCT : undefined;
      if (col in inputs) put(calc, ref, inputs[col], col === "AO" || col === "AP" ? { name: F, color: { argb: "FF64748B" } } : BLUE, fmt);
      else put(calc, ref, formulas[col], col === "Z" ? GREEN : ["J", "K", "M", "R"].includes(col) ? RED : BLACK, fmt);
    });
  }
  calc.addConditionalFormatting({ ref: `A2:AY${C_LAST}`, rules: [{ type: "expression", priority: 1, formulae: [`LEFT($AC2,9)="NEVALIDAT"`], style: { fill: { type: "pattern", pattern: "solid", bgColor: { argb: "FFFDE2E2" } } } }] });
  calc.addConditionalFormatting({ ref: `AQ2:AQ${C_LAST}`, rules: [{ type: "expression", priority: 2, formulae: [`$AQ2="DIFERENȚĂ"`], style: { font: { color: { argb: "FFC00000" }, bold: true } } }] });
  for (let r = 2; r <= C_LAST; r++) {
    calc.getCell(`H${r}`).dataValidation = { type: "list", allowBlank: true, formulae: ['"RM,EXPORT"'] };
  }
  cols.forEach(([col]) => { calc.getColumn(col).width = 13; });
  widths(calc, { A: 11, B: 8, C: 9, AC: 34, AD: 16, AE: 18, AF: 14, AG: 22, AH: 20, AJ: 11, AN: 16, AQ: 16, AR: 15, AS: 15, AT: 12, AU: 11, AV: 9, AW: 14, AX: 24, AY: 12 });

  // =========================================================== Titulari
  const tit = wb.addWorksheet("Titulari", { views: [{ showGridLines: false, state: "frozen", xSplit: 2, ySplit: 4 }] });
  title(tit, "Titulari — centralizare și situația decontărilor", "Formule SUMIFS din „Calcul tranzacții” (doar tranzacțiile validate) • decontări conform art. 6.29 și 6.34 • soldul reportat ține cont de plățile efectiv executate");
  // Column of each figure (the Rezumat and the tests read them by name).
  const TITULARI: Array<[string, string]> = [
    ["id", "Titular ID"], ["name", "Denumire"], ["type", "Tip"], ["residency", "Rezidență"], ["vat", "Statut TVA"], ["films", "Filme"],
    ["purchases", "Achiziții"], ["price", "Valoarea achizițiilor (P)"], ["monetary", "Valoarea monetară netă (V)"], ["br", "Baza de repartizare (BR)"],
    ["rt", "Remunerația fără TVA (RT)"], ["tvat", "TVA factură adăugată (TVAt)"], ["invoice", "Total factură (RT + TVAt)"], ["tvad", "TVA deductibilă (TVAd)"],
    ["ir", "Impozit reținut (IR)"], ["net", "Total de achitat (RT + TVAt − IR)"], ["ra", "Partea agregatorului (RA)"], ["result", "Rezultat agregator"],
    ["unvalidated", "Tranzacții nevalidate"], ["previous", "Sold reportat precedent"], ["paid", "Plăți efectuate în perioadă"], ["total", "Total acumulat"],
    ["pending", "din care în curs de decontare"], ["exigible", "Exigibil (decontat)"], ["threshold", "Prag minim"], ["ended", "Contract încetat"],
    ["available", "DISPONIBIL PENTRU PLATĂ"], ["paidAfter", "Plăți executate pentru lună (după închidere)"], ["toPay", "Rest de plată"],
    ["carried", "Sold reportat final (după plățile executate)"], ["carriedIfPaid", "Sold reportat după plata integrală a disponibilului"],
  ];
  const TC = Object.fromEntries(TITULARI.map(([key], i) => [key, colLetter(i + 1)])) as Record<string, string>;
  header(tit, 4, TITULARI.map(([, label]) => label), 1, 58);
  const T_FIRST = 5, T_LAST = T_FIRST + HROWS - 1;
  const T_MONEY = new Set(["price", "monetary", "br", "rt", "tvat", "invoice", "tvad", "ir", "net", "ra", "result", "previous", "paid", "total", "pending", "exigible", "threshold", "available", "paidAfter", "toPay", "carried", "carriedIfPaid"]);
  for (let i = 0; i < HROWS; i++) {
    const r = T_FIRST + i, pr = H_FIRST + i;
    const by = `${ccol("C")},$A${r}`;
    const s = (col: string) => `=IF($A${r}="","",SUMIFS(${ccol(col)},${by},${OK}))`;
    const c = (key: string) => `${TC[key]}${r}`;
    const row: Record<string, string> = {
      id: `=IF(${PAR}!$A$${pr}="","",${PAR}!$A$${pr})`, name: `=IF($A${r}="","",${PAR}!$B$${pr})`, type: `=IF($A${r}="","",${PAR}!$C$${pr})`,
      residency: `=IF($A${r}="","",${PAR}!$D$${pr})`, vat: `=IF($A${r}="","",IF(${PAR}!$E$${pr}="","NECOMPLETAT",${PAR}!$E$${pr}))`,
      films: `=IF($A${r}="","",COUNTIFS(${fcol("C")},$A${r}))`, purchases: `=IF($A${r}="","",COUNTIFS(${by}))`, price: `=IF($A${r}="","",SUMIFS(${ccol("I")},${by}))`,
      monetary: s("L"), br: s("S"), rt: s("T"), tvat: s("V"), invoice: s("AR"), tvad: s("W"), ir: s("Y"), net: s("Z"), ra: s("AA"), result: s("AB"),
      unvalidated: `=IF($A${r}="","",COUNTIFS(${by},${ccol("AC")},"NEVALIDAT*"))`,
      previous: `=IF($A${r}="","",N(${PAR}!$M$${pr}))`, paid: `=IF($A${r}="","",N(${PAR}!$N$${pr}))`,
      total: `=IF($A${r}="","",${c("previous")}+${c("net")}-${c("paid")})`,
      pending: `=IF($A${r}="","",SUMIFS(${ccol("Z")},${by},${OK},${ccol("AH")},"În curs de decontare"))`,
      exigible: `=IF($A${r}="","",${c("total")}-${c("pending")})`,
      threshold: `=IF($A${r}="","",IF(${PAR}!$K$${pr}="",${P_MIN},${PAR}!$K$${pr}))`, ended: `=IF($A${r}="","",IF(${PAR}!$O$${pr}="","NU",${PAR}!$O$${pr}))`,
      available: `=IF($A${r}="","",IF(${c("unvalidated")}>0,0,IF(OR(${c("ended")}="DA",${c("exigible")}>=${c("threshold")}),MAX(0,${c("exigible")}),0)))`,
      paidAfter: `=IF($A${r}="","",N(${PAR}!$P$${pr}))`,
      toPay: `=IF($A${r}="","",MAX(0,${c("available")}-${c("paidAfter")}))`,
      carried: `=IF($A${r}="","",${c("total")}-${c("paidAfter")})`,
      carriedIfPaid: `=IF($A${r}="","",${c("total")}-${c("available")})`,
    };
    TITULARI.forEach(([key]) => put(tit, c(key), row[key], key === "net" || key === "available" ? GREEN : key === "ir" || key === "unvalidated" ? RED : BLACK, T_MONEY.has(key) ? MONEY : undefined));
  }
  const T_TOT = T_LAST + 1;
  put(tit, `A${T_TOT}`, "TOTAL", BOLD, undefined, { fill: TOT_FILL });
  TITULARI.forEach(([key]) => {
    if (key !== "purchases" && key !== "unvalidated" && !T_MONEY.has(key)) return;
    if (key === "threshold") return;
    put(tit, `${TC[key]}${T_TOT}`, `=SUM(${TC[key]}${T_FIRST}:${TC[key]}${T_LAST})`, BOLD, T_MONEY.has(key) ? MONEY : undefined, { fill: TOT_FILL });
  });
  widths(tit, { A: 10, B: 22, C: 6, D: 10, E: 14 });
  TITULARI.slice(5).forEach(([key]) => { tit.getColumn(TC[key]).width = 13; });

  // =========================================================== Rezumat
  const rez = wb.addWorksheet("Rezumat", { views: [{ showGridLines: false }] });
  title(rez, "Raportul filmelor tale", "Filmoteca.md • raport lunar al titularului (art. 6.27) • valorile sunt formule din „Calcul tranzacții”");
  put(rez, "A4", "Titular ID (alegeți din listă)", BOLD, undefined, { fill: SEC_FILL });
  put(rez, "B4", holders[0] ? holderCode(holders[0]) : "", { name: F, color: { argb: "FF0000FF" }, bold: true, size: 12 }, undefined, { fill: fill("FFFFF7D6") });
  rez.getCell("B4").dataValidation = { type: "list", allowBlank: false, formulae: [`${PAR}!$A$${H_FIRST}:$A$${H_FIRST + Math.max(0, holders.length - 1)}`] };
  rez.getCell("C4").value = holders.length > 1 ? "← alegeți alt titular: tot raportul se recalculează" : ""; rez.getCell("C4").font = NOTE;
  const hm = `MATCH($B$4,${H_ID},0)`;
  const tm = `MATCH($B$4,Titulari!$A$${T_FIRST}:$A$${T_LAST},0)`;
  const tval = (key: string) => `INDEX(Titulari!$${TC[key]}$${T_FIRST}:$${TC[key]}$${T_LAST},${tm})`;
  const selSum = (col: string, extra = "") => `SUMIFS(${ccol(col)},${ccol("C")},$B$4,${OK}${extra})`;

  let r = 6;
  const section = (label: string, withMoney = true) => {
    put(rez, `A${r}`, label, HDR, undefined, { fill: HDR_FILL });
    put(rez, `B${r}`, withMoney ? "MDL" : "", HDR, undefined, { fill: HDR_FILL, align: { horizontal: "center" } });
    put(rez, `C${r}`, withMoney ? "Ce înseamnă" : "", HDR, undefined, { fill: HDR_FILL });
    r++;
  };
  const line = (label: string, formula: string, note: string | null, kind: "text" | "money" | "int" | "key" | "status" | "minus" | "plus" | "sub" | "info" = "money") => {
    put(rez, `A${r}`, label, ["key", "status", "sub"].includes(kind) ? BOLD : BLACK);
    put(rez, `B${r}`, formula, kind === "key" ? GREEN : kind === "minus" ? RED : BLACK, ["money", "key", "minus", "plus", "sub", "info"].includes(kind) ? MONEY : kind === "int" ? "0" : undefined,
      { fill: kind === "key" ? KEY_FILL : kind === "sub" ? TOT_FILL : undefined, align: kind === "text" || kind === "status" ? { horizontal: "left" } : undefined });
    put(rez, `C${r}`, note, NOTE, undefined, { align: { wrapText: true, vertical: "top" } });
    if (kind === "text" || kind === "status") rez.mergeCells(`B${r}:C${r}`);
    return r++;
  };
  section("Datele titularului", false);
  line("Denumirea titularului", `=INDEX(${hcol("B")},${hm})`, null, "text");
  line("Titular ID", "=$B$4", null, "text");
  line("Tip persoană", `=IF(INDEX(${hcol("C")},${hm})="PJ","Persoană juridică (PJ)",IF(INDEX(${hcol("C")},${hm})="PF","Persoană fizică (PF)","NECOMPLETAT"))`, null, "text");
  line("Rezidență fiscală", `=IF(INDEX(${hcol("D")},${hm})="RM","Republica Moldova",IF(INDEX(${hcol("D")},${hm})="","NECOMPLETAT",INDEX(${hcol("D")},${hm})&" (nerezident)"))`, null, "text");
  line("Statut TVA", `=IF(INDEX(${hcol("E")},${hm})="","NECOMPLETAT — calcul nevalidat",IF(INDEX(${hcol("E")},${hm})="Plătitor","Plătitor TVA — TVA se adaugă pe factura ta"&IF(INDEX(${hcol("G")},${hm})="DA"," (deductibilă pentru agregator)"," (nedeductibilă pentru agregator)"),IF(INDEX(${hcol("E")},${hm})="Neplătitor","Neplătitor TVA","Neaplicabil (persoană fizică)")))`, null, "text");
  line("Perioada raportată", `=TEXT(${P_FROM},"dd.mm.yyyy")&" – "&TEXT(${P_TO},"dd.mm.yyyy")`, null, "text");
  line("Moneda raportului", `=${P_CUR}`, null, "text");
  line("Starea calculului", `=IF(${tval("unvalidated")}>0,"NEVALIDAT: "&IF(${tval("unvalidated")}=1,"1 tranzacție așteaptă",${tval("unvalidated")}&" tranzacții așteaptă")&" date fiscale","Validat — toate tranzacțiile au date fiscale complete")`, null, "status");
  r++;
  section("Indicatori principali");
  const kpiTotal = line("Valoarea totală a achizițiilor", `=SUMIFS(${ccol("I")},${ccol("C")},$B$4)`, "Prețul tuturor cumpărărilor filmelor tale, inclusiv partea plătită cu bonus și cumpărările rambursate. NU sunt bani încasați.");
  const kpiMoney = line("Valoarea monetară netă (bani încasați efectiv)", "", "Valoarea achizițiilor minus bonusurile și rambursările.");
  line("Numărul achizițiilor", `=COUNTIFS(${ccol("C")},$B$4)`, "De câte ori au fost cumpărate sau închiriate filmele tale.", "int");
  line("Spectatori unici", `=SUMPRODUCT((${crng("C")}=$B$4)/(COUNTIFS(${crng("C")},${crng("C")},${crng("AJ")},${crng("AJ")})+(${crng("C")}<>$B$4)))`, "Persoane diferite, după pseudonimul permanent (fără date personale).", "int");
  line("Spectatori plătitori unici", `=SUMPRODUCT((${crng("C")}=$B$4)*(${crng("L")}>0)*(${crng("AI")}<>"Returnată")/(COUNTIFS(${crng("C")},${crng("C")},${crng("AJ")},${crng("AJ")},${crng("L")},">0",${crng("AI")},"<>Returnată")+1-(${crng("C")}=$B$4)*(${crng("L")}>0)*(${crng("AI")}<>"Returnată")))`, "Spectatori care au plătit bani (nu doar bonus) și nu au primit banii înapoi.", "int");
  line("Achiziții rambursate", `=COUNTIFS(${ccol("C")},$B$4,${ccol("K")},">0")`, null, "int");
  line("Achiziții plătite doar cu bonus", `=SUMPRODUCT((${crng("C")}=$B$4)*(${crng("I")}>0)*(${crng("J")}>=${crng("I")}))`, null, "int");
  line("Numărul filmelor vândute", `=SUMPRODUCT((${fcol("A")}<>"")*(COUNTIFS(${ccol("B")},${fcol("A")},${ccol("C")},$B$4)>0))`, null, "int");
  const kpiRt = line("Remunerația ta fără TVA", "", "Baza de repartizare × procentul din contract. Aceeași, indiferent dacă ești sau nu plătitor TVA.");
  const kpiInv = line("Total factură (remunerație + TVA factură)", "", "Ce facturezi: remunerația plus TVA, dacă ești plătitor TVA; altfel egal cu remunerația.");
  const kpiSt = line("Total de achitat titularului", "", "Total factură minus impozitul reținut la sursă (doar persoane fizice).", "key");
  const kpiPer100 = line("Din fiecare 100 MDL încasați efectiv îți revin", "", "Remunerația fără TVA, după impozitul reținut, raportată la valoarea monetară netă. Nu include TVA din factura ta (o datorezi statului).");
  const kpiAv = line("Suma disponibilă pentru plată", "", "Suma care se poate vira, după prag și decontări.", "key");
  const kpiCarry = line("Sume reportate pentru perioadele următoare", "", "Rămân în evidența ta până la plată; scad doar după ce plata e executată.");
  r++;
  section("De la vânzări la suma de achitat");
  const wRm = line("   Vânzări în Republica Moldova", `=${selSum("I", `,${ccol("H")},"RM"`)}`, "informativ: valoarea achizițiilor cu TVA în RM", "info");
  const wEx = line("   Vânzări clasificate fiscal ca export", `=${selSum("I", `,${ccol("H")},"EXPORT"`)}`, "informativ: validate ca export, TVA 0%", "info");
  const wP = line("1. Valoarea totală a achizițiilor (P)", `=${selSum("I")}`, "prețul tuturor cumpărărilor validate — nu sunt bani încasați", "money");
  const wB = line("2. Bonusuri promoționale utilizate (B)", `=-${selSum("J")}`, "credit gratuit oferit de Filmoteca.md — nu sunt bani încasați", "minus");
  const wR = line("3. Rambursări monetare (R)", `=-${selSum("K")}`, "bani întorși spectatorilor pentru cumpărări anulate", "minus");
  const wV = line("4. Valoarea monetară netă (V = P − B − R)", `=${selSum("L")}`, "banii încasați efectiv pentru filmele tale", "sub");
  const wD = line("5. Deduceri comerciale admise (D)", `=-${selSum("M")}`, "comisionul efectiv App Store / Google Play + conversie; comisioanele bancare NU se scad", "minus");
  const wX = line("6. TVA aferentă vânzărilor (TVAc)", `=-${selSum("R")}`, "TVA datorată statului din vânzări; se scade pentru toți titularii (la export validat: 0)", "minus");
  const wBr = line("7. BAZA DE REPARTIZARE (BR = V − D − TVAc)", `=${selSum("S")}`, "venitul net fără TVA, care se împarte între tine și platformă", "sub");
  line("8. Cota contractuală a titularului", `=IF(COUNTIFS(${ccol("C")},$B$4,${OK})=0,"",IF(_xlfn.MINIFS(${ccol("Q")},${ccol("C")},$B$4,${OK})=_xlfn.MAXIFS(${ccol("Q")},${ccol("C")},$B$4,${OK}),TEXT(_xlfn.MINIFS(${ccol("Q")},${ccol("C")},$B$4,${OK}),"0%"),"diferă pe filme"))`, "din contractul fiecărui film", "text");
  const wRt = line("9. REMUNERAȚIA TITULARULUI FĂRĂ TVA (RT = BR × CT)", `=${selSum("T")}`, "partea ta; nu depinde de statutul TVA", "sub");
  line("   Partea contractuală a FILMOTECA.md (RA = BR − RT, informativ)", `=${selSum("AA")}`, "ce revine platformei din baza de repartizare după contract (ex. bază 100, contract 50/50: 50 tu, 50 FILMOTECA.md), indiferent de TVA sau impozit", "info");
  const wTv = line("10. TVA aferentă facturii tale (TVAt = RT × cota)", `=${selSum("V")}`, "se ADAUGĂ peste remunerație, doar dacă ești plătitor TVA; 0 altfel", "plus");
  const wInv = line("11. TOTAL FACTURĂ (RT + TVAt)", `=${selSum("AR")}`, "suma de pe factura ta", "sub");
  const wIr = line("12. Impozit reținut la sursă (IR = RT × cota)", `=-${selSum("Y")}`, "12% pentru persoane fizice, calculat pe remunerație; se virează la buget în numele tău", "minus");
  const wSt = line("13. TOTAL DE ACHITAT TITULARULUI (RT + TVAt − IR)", `=${selSum("Z")}`, null, "key");
  line("   TVA deductibilă pentru Filmoteca (informativ)", `=${selSum("W")}`, "se evidențiază separat; nu modifică baza de repartizare și nici remunerația ta", "info");
  r++;
  put(rez, `A${r}`, "Verificări de reconciliere", HDR, undefined, { fill: HDR_FILL }); put(rez, `B${r}`, "Rezultat", HDR, undefined, { fill: HDR_FILL }); put(rez, `C${r}`, "Regula verificată", HDR, undefined, { fill: HDR_FILL }); r++;
  const checkFirst = r;
  ([
    ["RM + export = total achiziții", `=IF(ROUND(B${wRm}+B${wEx}-B${wP},2)=0,"OK","EROARE")`],
    ["V = P − B − R", `=IF(ROUND(B${wP}+B${wB}+B${wR}-B${wV},2)=0,"OK","EROARE")`],
    ["BR = V − D − TVAc", `=IF(ROUND(B${wV}+B${wD}+B${wX}-B${wBr},2)=0,"OK","EROARE")`],
    ["Total factură = RT + TVAt", `=IF(ROUND(B${wRt}+B${wTv}-B${wInv},2)=0,"OK","EROARE")`],
    ["De achitat = RT + TVAt − IR", `=IF(ROUND(B${wInv}+B${wIr}-B${wSt},2)=0,"OK","EROARE")`],
    ["RT + RA = BR", `=IF(ROUND(B${wRt}+${selSum("AA")}-B${wBr},2)=0,"OK","EROARE")`],
    ["De achitat = totalul titularului din „Pe filme”", `=IF(ROUND(B${wSt}-SUMIFS('Pe filme'!$P$5:$P$${4 + FROWS},'Pe filme'!$C$5:$C$${4 + FROWS},$B$4),2)=0,"OK","EROARE")`],
    ["De achitat = rândul titularului din „Titulari”", `=IF(ROUND(B${wSt}-${tval("net")},2)=0,"OK","EROARE")`],
    ["Excel = valorile calculate de sistem", `=IF(COUNTIFS(${ccol("C")},$B$4,${ccol("AQ")},"DIFERENȚĂ")=0,"OK","EROARE")`],
  ] as Array<[string, string]>).forEach(([label, formula]) => { put(rez, `A${r}`, label); put(rez, `B${r}`, formula, BOLD, undefined, { align: { horizontal: "center" } }); r++; });
  const checkLast = r - 1;
  rez.addConditionalFormatting({ ref: `B${checkFirst}:B${checkLast}`, rules: [
    { type: "expression", priority: 1, formulae: [`B${checkFirst}="OK"`], style: { font: { color: { argb: "FF008000" }, bold: true } } },
    { type: "expression", priority: 2, formulae: [`B${checkFirst}<>"OK"`], style: { font: { color: { argb: "FFC00000" }, bold: true } } },
  ] });
  r++;
  section("Situația decontărilor");
  line("Sold reportat din perioadele precedente", `=${tval("previous")}`, "sume cuvenite neplătite încă (sub prag, nedecontate sau neplătite)");
  line("Suma de achitat aferentă perioadei curente", `=B${wSt}`, "pasul 13");
  line("Plăți efectuate în perioadă", `=-${tval("paid")}`, null, "minus");
  line("Total acumulat", `=${tval("total")}`, null, "sub");
  line("   din care în curs de decontare de la intermediari", `=-${tval("pending")}`, "sume nedecontate încă de App Store / Google Play: rămân în evidență până la decontare, fără o lună garantată", "minus");
  line("Prag minim de plată", `=${tval("threshold")}`, "art. 6.34; sub prag, suma se reportează");
  const avRow = line("DISPONIBIL PENTRU PLATĂ", `=${tval("available")}`, "se virează până la data de 20 a lunii următoare, după primirea documentelor fiscale", "key");
  line("Plăți executate pentru această lună (după închiderea ei)", `=-${tval("paidAfter")}`, "plățile efectiv virate pentru raportul acestei luni", "minus");
  line("Rest de plată", `=${tval("toPay")}`, "disponibil − plăți executate", "sub");
  const carryRow = line("Sume reportate pentru perioadele următoare (după plățile executate)", `=${tval("carried")}`, "total acumulat − plățile executate pentru lună; până la plată, întreaga sumă rămâne în sold");
  line("   Sold reportat după plata integrală a disponibilului", `=${tval("carriedIfPaid")}`, "informativ: soldul după ce se virează suma disponibilă", "info");
  rez.getCell(`B${kpiMoney}`).value = { formula: `B${wV}` };
  rez.getCell(`B${kpiRt}`).value = { formula: `B${wRt}` };
  rez.getCell(`B${kpiInv}`).value = { formula: `B${wInv}` };
  rez.getCell(`B${kpiSt}`).value = { formula: `B${wSt}` };
  rez.getCell(`B${kpiPer100}`).value = { formula: `IF(B${wV}=0,0,ROUND((B${wRt}+B${wIr})/B${wV}*100,2))` };
  rez.getCell(`B${kpiAv}`).value = { formula: `B${avRow}` };
  rez.getCell(`B${kpiCarry}`).value = { formula: `B${carryRow}` };
  r++;
  ["Aceeași regulă pentru toți titularii (PF / PJ, plătitori sau nu de TVA): procentul din contract se aplică bazei nete fără TVA; TVA facturii tale se adaugă peste remunerație.",
    "Comisioanele bancare (Visa, Mastercard, MIA, Apple Pay, Google Pay) și costurile tehnice sunt suportate de Filmoteca.md din partea sa — nu se scad din partea ta.",
    "Raportul se transmite lunar, până la data de 8 a lunii următoare; plata — până la data de 20, dacă suma disponibilă depășește pragul minim."]
    .forEach((text) => { rez.getCell(`A${r}`).value = text; rez.getCell(`A${r}`).font = NOTE; r++; });
  widths(rez, { A: 58, B: 22, C: 80 });

  // =========================================================== Pe filme
  const pf = wb.addWorksheet("Pe filme", { views: [{ showGridLines: false }] });
  title(pf, "Vânzări pe filme", "Formule SUMIFS din „Calcul tranzacții” • sumele financiare includ doar tranzacțiile validate");
  header(pf, 4, ["Film ID", "Titlul filmului", "Titular ID", "Cota contractuală", "Achiziții", "Valoarea achizițiilor", "Vânzări în RM", "Vânzări export",
    "Bonusuri și rambursări", "Deduceri comerciale admise", "Baza de repartizare", "Remunerația fără TVA", "TVA factură adăugată", "Impozit reținut",
    "Partea agregatorului", "Total de achitat titularului", "Tranzacții nevalidate"], 1, 48);
  for (let i = 0; i < FROWS; i++) {
    const rr = 5 + i, fr = F_FIRST + i;
    const by = `${ccol("B")},$A${rr}`;
    const s = (col: string, extra = "") => `=IF($A${rr}="","",SUMIFS(${ccol(col)},${by},${OK}${extra}))`;
    const row: Record<string, string> = {
      A: `=IF(${PAR}!$A$${fr}="","",${PAR}!$A$${fr})`, B: `=IF($A${rr}="","",${PAR}!$B$${fr})`, C: `=IF($A${rr}="","",${PAR}!$C$${fr})`, D: `=IF($A${rr}="","",${PAR}!$E$${fr})`,
      E: `=IF($A${rr}="","",COUNTIFS(${by}))`, F: `=IF($A${rr}="","",SUMIFS(${ccol("I")},${by}))`,
      G: `=IF($A${rr}="","",SUMIFS(${ccol("I")},${by},${ccol("H")},"RM"))`, H: `=IF($A${rr}="","",SUMIFS(${ccol("I")},${by},${ccol("H")},"EXPORT"))`,
      I: `=IF($A${rr}="","",SUMIFS(${ccol("J")},${by},${OK})+SUMIFS(${ccol("K")},${by},${OK}))`,
      J: s("M"), K: s("S"), L: s("T"), M: s("V"), N: s("Y"), O: s("AA"), P: s("Z"), Q: `=IF($A${rr}="","",COUNTIFS(${by},${ccol("AC")},"NEVALIDAT*"))`,
    };
    "ABCDEFGHIJKLMNOPQ".split("").forEach((col) => put(pf, `${col}${rr}`, row[col], col === "P" ? GREEN : "IJNQ".includes(col) ? RED : BLACK, col === "D" ? PCT : "ABCEQ".includes(col) ? undefined : MONEY));
  }
  const PF_TOT = 5 + FROWS;
  put(pf, `A${PF_TOT}`, "TOTAL", BOLD, undefined, { fill: TOT_FILL });
  "EFGHIJKLMNOPQ".split("").forEach((col) => put(pf, `${col}${PF_TOT}`, `=SUM(${col}5:${col}${PF_TOT - 1})`, BOLD, "EQ".includes(col) ? undefined : MONEY, { fill: TOT_FILL }));
  put(pf, `A${PF_TOT + 1}`, "Verificare: total = „Calcul tranzacții”", NOTE, undefined, { border: false });
  put(pf, `F${PF_TOT + 1}`, `=IF(ROUND(F${PF_TOT}-SUM(${ccol("I")}),2)=0,"OK","EROARE")`, BOLD, undefined, { border: false });
  put(pf, `P${PF_TOT + 1}`, `=IF(ROUND(P${PF_TOT}-SUMIFS(${ccol("Z")},${OK}),2)=0,"OK","EROARE")`, BOLD, undefined, { border: false });
  widths(pf, { A: 9, B: 22, C: 10, D: 11 });
  "EFGHIJKLMNOPQ".split("").forEach((col) => { pf.getColumn(col).width = 14; });

  // =========================================================== Pe zile
  const pz = wb.addWorksheet("Pe zile", { views: [{ showGridLines: false }] });
  title(pz, "Vânzări pe zile", "Pentru titularul ales în „Rezumat” • COUNTIFS / SUMIFS după data tranzacției");
  header(pz, 4, ["Data", "Ziua", "Achiziții", "Valoarea achizițiilor", "Total de achitat"]);
  const days = Math.min(400, Math.round((date(report.period.to).getTime() - date(report.period.from).getTime()) / 86400000) + 1);
  for (let i = 0; i < days; i++) {
    const rr = 5 + i;
    put(pz, `A${rr}`, i === 0 ? `=${P_FROM}` : `=A${rr - 1}+1`, BLACK, "dd.mm.yyyy");
    put(pz, `B${rr}`, `=CHOOSE(WEEKDAY(A${rr},2),"luni","marți","miercuri","joi","vineri","sâmbătă","duminică")`);
    const crit = `${ccol("AD")},">="&A${rr},${ccol("AD")},"<"&(A${rr}+1),${ccol("C")},Rezumat!$B$4`;
    put(pz, `C${rr}`, `=COUNTIFS(${crit})`, BLACK, "0");
    put(pz, `D${rr}`, `=SUMIFS(${ccol("I")},${crit})`, BLACK, MONEY);
    put(pz, `E${rr}`, `=SUMIFS(${ccol("Z")},${crit},${OK})`, GREEN, MONEY);
  }
  const PZ_TOT = 5 + days;
  put(pz, `A${PZ_TOT}`, "TOTAL", BOLD, undefined, { fill: TOT_FILL });
  "CDE".split("").forEach((col) => put(pz, `${col}${PZ_TOT}`, `=SUM(${col}5:${col}${PZ_TOT - 1})`, BOLD, col === "C" ? "0" : MONEY, { fill: TOT_FILL }));
  put(pz, `D${PZ_TOT + 1}`, `=IF(ROUND(D${PZ_TOT}-Rezumat!$B$${kpiTotal},2)=0,"OK","EROARE")`, BOLD, undefined, { border: false });
  put(pz, `E${PZ_TOT + 1}`, `=IF(ROUND(E${PZ_TOT}-Rezumat!$B$${wSt},2)=0,"OK","EROARE")`, BOLD, undefined, { border: false });
  widths(pz, { A: 13, B: 12, C: 11, D: 20, E: 20 });

  // =========================================================== Cum s-a vândut
  const cs = wb.addWorksheet("Cum s-a vândut", { views: [{ showGridLines: false }] });
  title(cs, "Cum s-a vândut", "Pentru titularul ales în „Rezumat” • comisioanele bancare nu se scad din partea titularului");
  const channels = [...new Set(rows.map((row) => row.channel ?? "Nespecificat"))];
  const blocks: Array<[string, string, Array<[string, string]>]> = [
    ["Regimul fiscal al vânzării", "H", [["RM", "Republica Moldova (TVA inclusă)"], ["EXPORT", "Export validat (TVA 0%)"]]],
    ["Cum au plătit spectatorii", "AG", channels.map((c) => [c, c])],
    ["Statutul decontării", "AH", [["Decontat", "Decontat (bani încasați)"], ["În curs de decontare", "În curs de decontare"]]],
  ];
  let cr = 4;
  blocks.forEach(([name, col, items]) => {
    header(cs, cr, [name, "Achiziții", "Valoarea achizițiilor", "Bonus", "Deduceri admise (magazin + conversie)", "Baza de repartizare", "Total de achitat"], 1, 36);
    const first = cr + 1;
    items.forEach(([key, label]) => {
      cr++;
      const crit = `${ccol(col)},"${key.replace(/"/g, '""')}",${ccol("C")},Rezumat!$B$4`;
      put(cs, `A${cr}`, label); put(cs, `B${cr}`, `=COUNTIFS(${crit})`, BLACK, "0"); put(cs, `C${cr}`, `=SUMIFS(${ccol("I")},${crit})`, BLACK, MONEY);
      put(cs, `D${cr}`, `=SUMIFS(${ccol("J")},${crit},${OK})`, RED, MONEY); put(cs, `E${cr}`, `=SUMIFS(${ccol("M")},${crit},${OK})`, RED, MONEY);
      put(cs, `F${cr}`, `=SUMIFS(${ccol("S")},${crit},${OK})`, BLACK, MONEY); put(cs, `G${cr}`, `=SUMIFS(${ccol("Z")},${crit},${OK})`, GREEN, MONEY);
    });
    cr++;
    put(cs, `A${cr}`, "TOTAL", BOLD, undefined, { fill: TOT_FILL });
    "BCDEFG".split("").forEach((c) => put(cs, `${c}${cr}`, `=SUM(${c}${first}:${c}${cr - 1})`, BOLD, c === "B" ? "0" : MONEY, { fill: TOT_FILL }));
    cr += 3;
  });
  cs.getCell(`A${cr - 1}`).value = "Apple Pay ≠ App Store și Google Pay ≠ Google Play: Apple Pay / Google Pay sunt plăți cu cardul (comision bancar, nu se scade); App Store / Google Play rețin un comision de magazin, care se scade la valoarea efectivă. Dacă magazinul a achitat el TVA, aceasta e deja în deducerea lui și nu se mai scade încă o dată.";
  cs.getCell(`A${cr - 1}`).font = NOTE;
  widths(cs, { A: 34, B: 11, C: 18, D: 12, E: 20, F: 18, G: 18 });

  // =========================================================== Lista vânzărilor
  const lv = wb.addWorksheet("Lista vânzărilor", { views: [{ showGridLines: false }] });
  title(lv, "Lista vânzărilor", "Fără date personale ale spectatorilor • fiecare rând = un rând din „Calcul tranzacții”");
  const lmap: Array<[string, string, string | undefined]> = [["Data", "AD", "dd.mm.yyyy hh:mm"], ["Transaction ID", "A", undefined], ["Film", "AE", undefined], ["Titular ID", "C", undefined],
    ["Contract ID", "AF", undefined], ["Ofertă (durată · calitate)", "AN", undefined], ["Spectator (pseudonim)", "AJ", undefined],
    ["Regim", "H", undefined], ["Canal de plată", "AG", undefined], ["Preț", "I", MONEY], ["Bonus", "J", MONEY], ["Rambursare", "K", MONEY], ["Deduceri admise", "M", MONEY],
    ["TVA colectată", "P", MONEY], ["Baza de repartizare", "S", MONEY], ["Cota", "Q", PCT], ["Remunerație fără TVA", "T", MONEY], ["TVA factură", "V", MONEY], ["Impozit reținut", "Y", MONEY], ["De achitat", "Z", MONEY],
    ["Statut", "AI", undefined], ["Decontare", "AH", undefined], ["Validare", "AC", undefined]];
  header(lv, 4, lmap.map((m) => m[0]), 1, 36);
  rows.forEach((_, i) => {
    const rr = 5 + i;
    lmap.forEach(([, src, fmt], j) => put(lv, `${colLetter(j + 1)}${rr}`, `=${CALC}!${src}${2 + i}`, src === "Z" ? GREEN : ["J", "K", "M", "Y"].includes(src) ? RED : BLACK, fmt));
  });
  const LV_TOT = 5 + rows.length;
  put(lv, `A${LV_TOT}`, "TOTAL", BOLD, undefined, { fill: TOT_FILL });
  lmap.forEach(([, , fmt], j) => { if (fmt === MONEY) put(lv, `${colLetter(j + 1)}${LV_TOT}`, `=SUM(${colLetter(j + 1)}5:${colLetter(j + 1)}${LV_TOT - 1})`, BOLD, MONEY, { fill: TOT_FILL }); });
  widths(lv, { A: 16, B: 11, C: 18, D: 9, E: 14, F: 16, G: 12, H: 9, I: 20, U: 11, V: 18, W: 30 });

  // =========================================================== Explicații
  const ex = wb.addWorksheet("Explicații", { views: [{ showGridLines: false }] });
  title(ex, "Cum se citește raportul", "Termeni, formule, culori și puncte care așteaptă validare");
  let er = 4;
  const table = (head: [string, string], items: Array<[string, string]>, firstFont: object = BOLD) => {
    header(ex, er, head, 1, 24);
    items.forEach(([a, b]) => { er++; put(ex, `A${er}`, a, firstFont, undefined, { align: { wrapText: true, vertical: "top" } }); put(ex, `B${er}`, b, BLACK, undefined, { align: { wrapText: true, vertical: "top" } }); });
    er += 2;
  };
  table(["Termen / variabilă", "Explicație"], [
    ["Valoarea totală a achizițiilor (P)", "Prețul tuturor cumpărărilor filmelor tale, cu TVA inclus, inclusiv partea plătită cu bonus și cumpărările rambursate. NU sunt bani încasați."],
    ["Bonus promoțional (B)", "Credit oferit gratuit de Filmoteca.md. Nu este venit monetar și nu se împarte (art. 6.4)."],
    ["Rambursare monetară (R)", "Bani întorși spectatorului. Tranzacția rambursată se regularizează: remunerația devine 0."],
    ["Valoare monetară netă (V)", "V = P − B − R: banii încasați efectiv."],
    ["Deduceri comerciale admise (D)", "Comisionul efectiv al App Store / Google Play + costul de conversie + alte deduceri din contract. Comisioanele bancare (Visa, Mastercard, MIA, Apple Pay, Google Pay, PayNet) NU se deduc."],
    ["Bază brută fiscală (BF)", "Baza pe care se calculează TVA la vânzare: P − R − B (bonusul exclus, dacă parametrul este NU)."],
    ["TVA aferentă vânzărilor (TVAc)", "TVAc = BF × cota / (1 + cota). La 99 MDL cu TVA 20% inclusă: 16,50 MDL. La export validat: 0. Dacă magazinul (App Store) a achitat el TVA, partea respectivă (coloana AS) nu mai are TVAc: e deja în D."],
    ["Regimul vânzării (RM / EXPORT)", "Un spectator din străinătate nu înseamnă automat export fără TVA: accesul online poate avea alt tratament. Regimul se stabilește în sistem pentru fiecare vânzare."],
    ["Baza de repartizare (BR)", "BR = V − D − TVAc, aceeași pentru toți titularii (PF / PJ, plătitori sau nu de TVA). Se împarte între titular și agregator."],
    ["Remunerația titularului (RT)", "RT = BR × CT: remunerația fără TVA. Statutul TVA al titularului nu o modifică."],
    ["TVA factura titularului (TVAt)", "TVAt = RT × cota TVA a facturii, ADĂUGATĂ peste remunerație (nu extrasă din ea). 0 pentru neplătitori."],
    ["Total factură", "RT + TVAt: suma facturată de titular."],
    ["TVA deductibilă (TVAd)", "TVAd = TVAt dacă e deductibilă pentru agregator, altfel 0 (la deductibilitate parțială: suma efectiv deductibilă). Se evidențiază separat și nu modifică BR."],
    ["Impozit reținut la sursă (IR)", "IR = RT × cota (12% pentru PF rezidentă), calculat pe remunerație, separat de TVA. Se virează la buget în numele titularului."],
    ["Total de achitat (ST)", "ST = RT + TVAt − IR: suma virată titularului."],
    ["Din fiecare 100 MDL încasați", "(RT − IR) / V × 100: cât din banii încasați efectiv îți revine ca remunerație, după impozit, fără TVA din factura ta."],
    ["Partea contractuală a agregatorului (RA)", "RA = BR − RT. Nu este profitul net al agregatorului."],
    ["Rezultat agregator", "V − D − TVAc − RT − TVAt + TVAd: ce rămâne agregatorului înainte de costurile proprii, cu TVA deductibilă recuperată."],
    ["Disponibil pentru plată", "Sold precedent + suma de achitat curentă − plăți − sume în curs de decontare, dacă depășește pragul minim sau contractul a încetat."],
    ["Sume reportate pentru perioadele următoare", "Total acumulat − plățile executate pentru lună. Până la executarea plății întreaga sumă rămâne în sold; separat se arată soldul după plata integrală a disponibilului."],
    ["Contract ID", "Codul contractului pornește de la titular: T0001-C001, T0001-C002… Toate versiunile aceluiași contract păstrează codul; referința documentului semnat apare separat."],
    ["Spectator (pseudonim)", "Cod permanent al spectatorului în rapoartele acestui titular (S000001, S000002…, în ordinea primei achiziții). Fiecare titular are numerotarea lui: codul nu identifică persoana și nu poate fi legat de codurile altui titular."],
    ["Ofertă (durată · calitate)", "Durata accesului și calitatea, de ex. „48 ore · HD” sau „7 zile · 4K”; tipul accesului (închiriere / cumpărare), durata și calitatea sunt și în coloane separate (AT–AV)."],
    ["În curs de decontare", "Sume din vânzările prin App Store / Google Play pe care magazinul nu le-a decontat încă. Rămân în evidență până la decontare și nu intră în suma disponibilă pentru plată înainte de ea."],
    ["Versiune fiscală / contract", "Fiecare rând folosește statutul fiscal și procentul contractual în vigoare la data vânzării (coloanele AW, AX și tabelele de versiuni din „Parametri fiscali”). O schimbare în timpul perioadei nu modifică rândurile de dinainte."],
    ["Valoare sistem", "Coloanele AO–AP din „Calcul tranzacții” arată ce a calculat sistemul; AQ semnalează orice diferență față de formulele Excel."],
  ]);
  table(["Regulă de calcul", "Cum se aplică"], [
    ["Rotunjire", "2 zecimale, jumătate în sus (ROUND), pe tranzacție, după fiecare înmulțire sau împărțire. Totalurile sunt sume ale valorilor rotunjite (pot apărea diferențe de 1 ban față de un calcul pe total). Sistemul folosește aceeași regulă, în aritmetică zecimală."],
    ["Intervale", "Totalurile citesc coloanele întregi din „Calcul tranzacții”: un rând adăugat sub cele existente (cu formulele copiate) intră automat în calcul. Foile sunt pregătite pentru numărul de titulari, filme și tranzacții din raport, plus rânduri libere."],
    ["Tranzacții nevalidate", "Dacă lipsesc date fiscale obligatorii, rândul e marcat „NEVALIDAT” (roșu) și nu intră în totalurile financiare și nici în suma de plată."],
    ["Rapoarte închise", "O lună închisă nu se modifică. O corecție ulterioară (ex. retur) apare ca regularizare în luna în care are loc."],
  ]);
  table(["Culoare", "Semnificație"], [["Albastru", "date de intrare și parametri modificabili"], ["Negru", "rezultate calculate prin formule"], ["Verde", "sume nete cuvenite titularului"], ["Roșu", "deduceri, rambursări, impozite și erori"]]);
  widths(ex, { A: 42, B: 120 });

  // =========================================================== Teste fiscale
  addTestsSheet(wb, P_VAT, P_BONUS, { ccol, crng, OK, T_TOT, TC, PF_TOT, LV_TOT, LV_PRICE: colLetter(lmap.findIndex((m) => m[1] === "I") + 1), checkFirst, checkLast });

  // Same identity on every sheet, printed or on screen (header and footer of each page).
  const generated = new Intl.DateTimeFormat("ro-RO", { day: "2-digit", month: "2-digit", year: "numeric", hour: "2-digit", minute: "2-digit" }).format(new Date());
  const period = `${report.period.from.split("-").reverse().join(".")} – ${report.period.to.split("-").reverse().join(".")}`;
  const xl = (text: string) => text.replace(/&/g, "&&");
  wb.eachSheet((ws: Ws) => {
    ws.headerFooter = {
      oddHeader: `&L&"Arial,Bold"&14FILMOTECA&KB91C1C.md&R&"Arial"&9Perioada raportată: ${xl(period)}`,
      oddFooter: `&L&"Arial"&7${xl(REPORT_ISSUER)}\nGenerat la ${xl(generated)}&R&"Arial"&8Pagina &P din &N`,
    };
  });
  // Row 3 is free on every report layout: the cells of the sheet keep their addresses.
  rez.getCell("A3").value = `${REPORT_ISSUER} Generat la ${generated} • perioada raportată ${period}.`;
  rez.getCell("A3").font = NOTE;

  wb.views = [{ activeTab: 0 }] as any;
  const order = ["Rezumat", "Pe filme", "Titulari", "Pe zile", "Cum s-a vândut", "Lista vânzărilor", "Explicații", "Parametri fiscali", "Calcul tranzacții", "Teste fiscale"];
  // exceljs writes the sheets in orderNo order (spec §13: the seven report sheets first, then the three new ones).
  order.forEach((name, index) => { const ws = wb.getWorksheet(name); if (ws) (ws as any).orderNo = index; });

  const holderPart = holders.length === 1 ? `-${holderCode(holders[0])}` : "";
  const buffer = (await wb.xlsx.writeBuffer()) as ArrayBuffer;
  return { buffer, fileName: `raport-titular${holderPart}-${report.period.from}-${report.period.to}.xlsx` };
}

type TestsContext = {
  ccol: (l: string) => string; crng: (l: string) => string; OK: string; T_TOT: number; TC: Record<string, string>;
  PF_TOT: number; LV_TOT: number; LV_PRICE: string; checkFirst: number; checkLast: number;
};

/**
 * The six scenarios, scenario D, TEST 1–6 and §15 on the v4 rule, the client's acceptance tests A–E,
 * the economic equality of the split (the VAT status never changes RT nor RA), the threshold test
 * with executed payouts, and the reconciliation checks.
 */
function addTestsSheet(wb: any, P_VAT: string, P_BONUS: string, ctx: TestsContext) {
  const tf = wb.addWorksheet("Teste fiscale", { properties: { tabColor: { argb: "FF008000" } }, views: [{ showGridLines: false, state: "frozen", xSplit: 2, ySplit: 4 }] });
  title(tf, "Teste fiscale — scenariile, testele de acceptare A–E și verificările (regula v4)", "Aceleași formule ca în „Calcul tranzacții” • albastru = date de test • „Așteptat” = valorile cerute • aceeași bază fără TVA pentru toți titularii, TVA factură adăugată");
  header(tf, 4, ["Test", "Descriere", "Tip", "Rezidență", "Plătitor TVA", "TVA deductibilă", "Regim", "P", "B", "R", "V", "D", "BF", "Cota TVA", "TVAc", "CT", "TVA exclusă (= TVAc)", "BR", "RT",
    "Cota TVA factură", "TVAt", "TVAd", "Cota IR", "IR", "De achitat (RT + TVAt − IR)", "RA", "Rezultat agregator", "Validare", "Așteptat BR", "Așteptat RT", "Așteptat TVAt", "Așteptat IR", "Așteptat de achitat",
    "Așteptat RA", "Așteptat TVAd", "Așteptat rezultat agregator", "REZULTAT"], 1, 40);
  // [id, description, type, residency, VAT payer, deductible, regime, P, B, R, D, CT, invoice VAT, IR rate, expected [BR, RT, TVAt, IR, de achitat, RA, TVAd, aggregator]]
  const tests: Array<[string, string, string, string, string | null, string | null, string, number, number, number, number, number, number, number, number[] | "NEVALIDAT"]> = [
    ["S1", "RM • PJ plătitor TVA, TVA deductibilă", "PJ", "RM", "DA", "DA", "RM", 120, 0, 0, 0, 0.5, 0.2, 0, [100, 50, 10, 0, 60, 50, 10, 50]],
    ["S2", "RM • PJ neplătitor TVA", "PJ", "RM", "NU", "NU", "RM", 120, 0, 0, 0, 0.5, 0, 0, [100, 50, 0, 0, 50, 50, 0, 50]],
    ["S3", "RM • PF rezidentă, reținere 12%", "PF", "RM", "NU", "NU", "RM", 120, 0, 0, 0, 0.5, 0, 0.12, [100, 50, 0, 6, 44, 50, 0, 50]],
    ["S4", "Export • PJ plătitor TVA, TVA deductibilă", "PJ", "RM", "DA", "DA", "EXPORT", 120, 0, 0, 0, 0.5, 0.2, 0, [120, 60, 12, 0, 72, 60, 12, 60]],
    ["S5", "Export • PJ neplătitor TVA", "PJ", "RM", "NU", "NU", "EXPORT", 120, 0, 0, 0, 0.5, 0, 0, [120, 60, 0, 0, 60, 60, 0, 60]],
    ["S6", "Export • PF rezidentă, reținere 12%", "PF", "RM", "NU", "NU", "EXPORT", 120, 0, 0, 0, 0.5, 0, 0.12, [120, 60, 0, 7.2, 52.8, 60, 0, 60]],
    ["S-D", "RM • PJ plătitor TVA, TVA nedeductibilă (§8.5.D)", "PJ", "RM", "DA", "NU", "RM", 120, 0, 0, 0, 0.5, 0.2, 0, [100, 50, 10, 0, 60, 50, 0, 40]],
    ["TEST 1", "Cotă 40% • RM • PJ neplătitor TVA", "PJ", "RM", "NU", "NU", "RM", 120, 0, 0, 0, 0.4, 0, 0, [100, 40, 0, 0, 40, 60, 0, 60]],
    ["TEST 2", "Deduceri admise 36 • export • PJ neplătitor", "PJ", "RM", "NU", "NU", "EXPORT", 120, 0, 0, 36, 0.5, 0, 0, [84, 42, 0, 0, 42, 42, 0, 42]],
    ["TEST 3", "Comision bancar 3 (NU se deduce) • RM • PJ neplătitor", "PJ", "RM", "NU", "NU", "RM", 120, 0, 0, 0, 0.5, 0, 0, [100, 50, 0, 0, 50, 50, 0, 50]],
    ["TEST 4", "Rambursare integrală 120 • RM • PJ neplătitor", "PJ", "RM", "NU", "NU", "RM", 120, 0, 120, 0, 0.5, 0, 0, [0, 0, 0, 0, 0, 0, 0, 0]],
    ["TEST 6", "Statut TVA necompletat • PJ", "PJ", "RM", null, null, "RM", 120, 0, 0, 0, 0.5, 0, 0, "NEVALIDAT"],
    ["§15 a", "Exemplu §15 • vânzări RM 7.200 • PJ plătitor TVA", "PJ", "RM", "DA", "DA", "RM", 7200, 0, 0, 0, 0.5, 0.2, 0, [6000, 3000, 600, 0, 3600, 3000, 600, 3000]],
    ["§15 b", "Exemplu §15 • export 4.800 • PJ plătitor TVA", "PJ", "RM", "DA", "DA", "EXPORT", 4800, 0, 0, 0, 0.5, 0.2, 0, [4800, 2400, 480, 0, 2880, 2400, 480, 2400]],
    ["A", "Acceptare A • RM 99, fără comisioane • PJ plătitor TVA, 50%", "PJ", "RM", "DA", "DA", "RM", 99, 0, 0, 0, 0.5, 0.2, 0, [82.5, 41.25, 8.25, 0, 49.5, 41.25, 8.25, 41.25]],
    ["B", "Acceptare B • RM 99, fără comisioane • PJ neplătitor, 50%", "PJ", "RM", "NU", "NU", "RM", 99, 0, 0, 0, 0.5, 0, 0, [82.5, 41.25, 0, 0, 41.25, 41.25, 0, 41.25]],
    ["C", "Acceptare C • export validat 99 • PJ plătitor TVA, 50%", "PJ", "RM", "DA", "DA", "EXPORT", 99, 0, 0, 0, 0.5, 0.2, 0, [99, 49.5, 9.9, 0, 59.4, 49.5, 9.9, 49.5]],
    ["D", "Acceptare D • export validat 99 • PJ neplătitor, 50%", "PJ", "RM", "NU", "NU", "EXPORT", 99, 0, 0, 0, 0.5, 0, 0, [99, 49.5, 0, 0, 49.5, 49.5, 0, 49.5]],
    ["E", "Acceptare E • RM 99 prin App Store, deduceri 16,04 • PJ plătitor TVA, 50%", "PJ", "RM", "DA", "DA", "RM", 99, 0, 0, 16.04, 0.5, 0.2, 0, [66.46, 33.23, 6.65, 0, 39.88, 33.23, 6.65, 33.23]],
  ];
  const testRow = new Map<string, number>();
  tests.forEach((t, i) => {
    const r = 5 + i;
    testRow.set(t[0], r);
    const [id, desc, typ, res, vp, ded, reg, P, B, R, D, CT, UV, XR, exp] = t;
    const vals: Record<string, unknown> = { A: id, B: desc, C: typ, D: res, E: vp, F: ded, G: reg, H: P, I: B, J: R, L: D, P: CT, T: UV, W: XR };
    const f: Record<string, string> = {
      K: `=H${r}-I${r}-J${r}`, M: `=H${r}-J${r}-IF(${P_BONUS}="DA",0,I${r})`, N: `=IF(G${r}="RM",${P_VAT},IF(G${r}="EXPORT",0,""))`, O: `=ROUND(M${r}*N${r}/(1+N${r}),2)`,
      Q: `=O${r}`, R: `=K${r}-L${r}-Q${r}`, S: `=ROUND(R${r}*P${r},2)`, U: `=ROUND(S${r}*T${r},2)`,
      V: `=IF(F${r}="DA",U${r},0)`, X: `=ROUND(S${r}*W${r},2)`, Y: `=S${r}+U${r}-X${r}`, Z: `=R${r}-S${r}`, AA: `=K${r}-L${r}-O${r}-S${r}-U${r}+V${r}`,
      AB: `=IF(OR(C${r}="",D${r}="",E${r}="",F${r}="",P${r}=""),"NEVALIDAT: date fiscale lipsă",IF(D${r}<>"RM","NEVALIDAT: titular nerezident",IF(AND(C${r}="PF",E${r}="DA"),"NEVALIDAT: regim neacoperit",IF(AND(F${r}="DA",E${r}<>"DA"),"NEVALIDAT: TVA deductibilă fără statut",IF(K${r}<0,"NEVALIDAT: bonus + rambursare > preț","OK")))))`,
    };
    ["A", "B", "C", "D", "E", "F", "G", "H", "I", "J", "K", "L", "M", "N", "O", "P", "Q", "R", "S", "T", "U", "V", "W", "X", "Y", "Z", "AA", "AB"].forEach((col) => {
      const fmt = ["N", "P", "T", "W"].includes(col) ? PCT : ["A", "B", "C", "D", "E", "F", "G", "AB"].includes(col) ? undefined : MONEY;
      if (col in vals) put(tf, `${col}${r}`, vals[col], BLUE, fmt, col === "B" ? { align: { wrapText: true } } : {});
      else put(tf, `${col}${r}`, f[col], col === "Y" ? GREEN : BLACK, fmt);
    });
    const expCols = ["AC", "AD", "AE", "AF", "AG", "AH", "AI", "AJ"];
    const gotCols = ["R", "S", "U", "X", "Y", "Z", "V", "AA"];
    if (exp === "NEVALIDAT") {
      expCols.forEach((c) => put(tf, `${c}${r}`, "—", BLUE));
      put(tf, `AK${r}`, `=IF(LEFT(AB${r},9)="NEVALIDAT","PASS","FAIL")`, BOLD);
    } else {
      expCols.forEach((c, k) => put(tf, `${c}${r}`, exp[k], BLUE, MONEY));
      put(tf, `AK${r}`, `=IF(AND(AB${r}="OK",${gotCols.map((g, k) => `ROUND(${g}${r}-${expCols[k]}${r},2)=0`).join(",")}),"PASS","FAIL")`, BOLD);
    }
  });
  const TEST_LAST = 4 + tests.length;

  // Economic equality: the titular's VAT status changes only the invoice VAT, never BR, RT nor RA.
  let r = TEST_LAST + 3;
  tf.getCell(`A${r}`).value = "Egalitatea economică a repartizării • statutul TVA nu schimbă baza, remunerația și partea agregatorului"; tf.getCell(`A${r}`).font = { name: F, bold: true, size: 12, color: { argb: NAVY } };
  header(tf, r + 1, ["Verificare", "Perechea comparată", "BR plătitor", "BR neplătitor", "RT plătitor", "RT neplătitor", "RA plătitor", "RA neplătitor", "REZULTAT"], 1, 30);
  const pairs: Array<[string, string, string, string]> = [
    ["EQ1", "RM 120: S1 (plătitor) ↔ S2 (neplătitor)", "S1", "S2"], ["EQ2", "RM 120: S-D (plătitor, TVA nedeductibilă) ↔ S2", "S-D", "S2"],
    ["EQ3", "Export 120: S4 ↔ S5", "S4", "S5"], ["EQ4", "RM 99: A ↔ B", "A", "B"], ["EQ5", "Export 99: C ↔ D", "C", "D"],
  ];
  const EQ_FIRST = r + 2;
  pairs.forEach(([id, label, a, b], i) => {
    const rr = EQ_FIRST + i, ra = testRow.get(a)!, rb = testRow.get(b)!;
    put(tf, `A${rr}`, id, BOLD); put(tf, `B${rr}`, label);
    [["C", `=R${ra}`], ["D", `=R${rb}`], ["E", `=S${ra}`], ["F", `=S${rb}`], ["G", `=Z${ra}`], ["H", `=Z${rb}`]].forEach(([col, formula]) => put(tf, `${col}${rr}`, formula, BLACK, MONEY));
    put(tf, `I${rr}`, `=IF(AND(ROUND(C${rr}-D${rr},2)=0,ROUND(E${rr}-F${rr},2)=0,ROUND(G${rr}-H${rr},2)=0),"PASS","FAIL")`, BOLD);
  });
  const EQ_LAST = EQ_FIRST + pairs.length - 1;

  r = EQ_LAST + 3;
  tf.getCell(`A${r}`).value = "TEST 5 — prag minim de plată (art. 6.34) și plăți executate • aceleași formule ca în „Titulari”"; tf.getCell(`A${r}`).font = { name: F, bold: true, size: 12, color: { argb: NAVY } };
  header(tf, r + 1, ["Luna", "Sold precedent", "De achitat curent", "Plăți efectuate", "În curs de decontare", "Total acumulat", "Exigibil", "Prag", "Contract încetat", "DISPONIBIL",
    "Plată executată pentru lună", "Sold reportat (după plăți executate)", "Așteptat disponibil", "Așteptat sold", "REZULTAT"], 1, 40);
  // [label, previous (null = the row above's carried balance), current, paid in month, pending, threshold, ended, executed payout, expected available, expected carried]
  const months: Array<[string, number | null, number, number, number, number, string, number, number, number]> = [
    ["Luna 1", 0, 850, 0, 0, 1000, "NU", 0, 0, 850],
    ["Luna 2 — înainte de plată", null, 200, 0, 0, 1000, "NU", 0, 1050, 1050],
    ["Luna 2 — după plată", 850, 200, 0, 0, 1000, "NU", 1050, 1050, 0],
    ["Ex. §14.5", 300, 800, 0, 0, 1000, "NU", 1100, 1100, 0],
    ["Încetare contract", 0, 400, 0, 0, 1000, "DA", 400, 400, 0],
  ];
  const T5_FIRST = r + 2;
  months.forEach(([lbl, sp, rc, pe, ic, prag, done, paid, eav, esold], i) => {
    const rr = T5_FIRST + i;
    put(tf, `A${rr}`, lbl, BOLD); put(tf, `B${rr}`, sp === null ? `=L${rr - 1}` : sp, sp === null ? BLACK : BLUE, MONEY);
    put(tf, `C${rr}`, rc, BLUE, MONEY); put(tf, `D${rr}`, pe, BLUE, MONEY); put(tf, `E${rr}`, ic, BLUE, MONEY);
    put(tf, `F${rr}`, `=B${rr}+C${rr}-D${rr}`, BLACK, MONEY); put(tf, `G${rr}`, `=F${rr}-E${rr}`, BLACK, MONEY); put(tf, `H${rr}`, prag, BLUE, MONEY); put(tf, `I${rr}`, done, BLUE);
    put(tf, `J${rr}`, `=IF(OR(I${rr}="DA",G${rr}>=H${rr}),MAX(0,G${rr}),0)`, GREEN, MONEY); put(tf, `K${rr}`, paid, BLUE, MONEY); put(tf, `L${rr}`, `=F${rr}-K${rr}`, BLACK, MONEY);
    put(tf, `M${rr}`, eav, BLUE, MONEY); put(tf, `N${rr}`, esold, BLUE, MONEY);
    put(tf, `O${rr}`, `=IF(AND(ROUND(J${rr}-M${rr},2)=0,ROUND(L${rr}-N${rr},2)=0),"PASS","FAIL")`, BOLD);
  });
  const T5_LAST = T5_FIRST + months.length - 1;

  r = T5_LAST + 3;
  tf.getCell(`A${r}`).value = "Reconcilierea datelor (tranzacții ↔ filme ↔ titulari ↔ listă ↔ sistem)"; tf.getCell(`A${r}`).font = { name: F, bold: true, size: 12, color: { argb: NAVY } };
  header(tf, r + 1, ["Verificare", "Regula", "Valoare A", "Valoare B", "REZULTAT"], 1, 30);
  const { ccol, crng, OK, TC } = ctx;
  const recs: Array<[string, string, string, string]> = [
    ["R1", "Σ preț: Calcul = Pe filme", `=SUM(${ccol("I")})`, `='Pe filme'!F${ctx.PF_TOT}`],
    ["R2", "Σ preț: Calcul = Titulari", `=SUM(${ccol("I")})`, `=Titulari!${TC.price}${ctx.T_TOT}`],
    ["R3", "Σ preț: Calcul = Lista vânzărilor", `=SUM(${ccol("I")})`, `='Lista vânzărilor'!${ctx.LV_PRICE}${ctx.LV_TOT}`],
    ["R4", "Σ BR validat: Calcul = Pe filme", `=SUMIFS(${ccol("S")},${OK})`, `='Pe filme'!K${ctx.PF_TOT}`],
    ["R5", "Σ de achitat validat: Pe filme = Titulari", `='Pe filme'!P${ctx.PF_TOT}`, `=Titulari!${TC.net}${ctx.T_TOT}`],
    ["R6", "RT + RA = BR (tranzacții validate)", `=SUMIFS(${ccol("T")},${OK})+SUMIFS(${ccol("AA")},${OK})`, `=SUMIFS(${ccol("S")},${OK})`],
    ["R7", "Fiecare rând: V − D − TVAc − BR = 0", `=SUMPRODUCT(ABS(${crng("L")}-${crng("M")}-${crng("R")}-${crng("S")}))`, "=0"],
    ["R8", "Fiecare rând: RT + TVAt − IR − de achitat = 0", `=SUMPRODUCT(ABS(${crng("T")}+${crng("V")}-${crng("Y")}-${crng("Z")}))`, "=0"],
    ["R9", "Fiecare rând: TVA exclusă = TVAc (aceeași bază pentru toți)", `=SUMPRODUCT(ABS(${crng("R")}-${crng("P")}))`, "=0"],
    ["R10", "Total factură = RT + TVAt (tranzacții validate)", `=SUMIFS(${ccol("AR")},${OK})`, `=SUMIFS(${ccol("T")},${OK})+SUMIFS(${ccol("V")},${OK})`],
    ["R11", "Sold reportat = total acumulat − plăți executate", `=Titulari!${TC.carried}${ctx.T_TOT}+Titulari!${TC.paidAfter}${ctx.T_TOT}`, `=Titulari!${TC.total}${ctx.T_TOT}`],
    ["R12", "Σ de achitat validat Excel = Σ sistem", `=SUMIFS(${ccol("Z")},${OK})`, `=SUMIFS(${ccol("AP")},${OK})`],
    ["R13", "Rânduri cu diferență sistem ↔ Excel", `=COUNTIF(${ccol("AQ")},"DIFERENȚĂ")`, "=0"],
  ];
  const REC_FIRST = r + 2;
  recs.forEach(([id, rule, a, b], i) => {
    const rr = REC_FIRST + i;
    put(tf, `A${rr}`, id, BOLD); put(tf, `B${rr}`, rule); put(tf, `C${rr}`, a, BLACK, MONEY); put(tf, `D${rr}`, b, BLACK, MONEY);
    put(tf, `E${rr}`, `=IF(ROUND(C${rr}-D${rr},2)=0,"PASS","FAIL")`, BOLD);
  });
  const REC_LAST = REC_FIRST + recs.length - 1;
  const total = tests.length + pairs.length + months.length + recs.length;
  const passed = `COUNTIF(AK5:AK${TEST_LAST},"PASS")+COUNTIF(I${EQ_FIRST}:I${EQ_LAST},"PASS")+COUNTIF(O${T5_FIRST}:O${T5_LAST},"PASS")+COUNTIF(E${REC_FIRST}:E${REC_LAST},"PASS")`;
  r = REC_LAST + 2;
  put(tf, `A${r}`, "TOATE TESTELE", { name: F, bold: true, size: 12, color: { argb: NAVY } }, undefined, { border: false });
  put(tf, `B${r}`, `=IF(${passed}=${total},"TRECUTE (${total} din ${total})","EȘUATE: "&(${total}-(${passed})))`, { name: F, bold: true, size: 12 }, undefined, { border: false });
  [`AK5:AK${TEST_LAST}`, `I${EQ_FIRST}:I${EQ_LAST}`, `O${T5_FIRST}:O${T5_LAST}`, `E${REC_FIRST}:E${REC_LAST}`].forEach((ref) => {
    const first = ref.split(":")[0];
    tf.addConditionalFormatting({ ref, rules: [
      { type: "expression", priority: 1, formulae: [`${first}="PASS"`], style: { fill: { type: "pattern", pattern: "solid", bgColor: { argb: "FFDCFCE7" } }, font: { color: { argb: "FF008000" }, bold: true } } },
      { type: "expression", priority: 2, formulae: [`${first}="FAIL"`], style: { fill: { type: "pattern", pattern: "solid", bgColor: { argb: "FFFDE2E2" } }, font: { color: { argb: "FFC00000" }, bold: true } } },
    ] });
  });
  tf.getColumn("A").width = 11; tf.getColumn("B").width = 44;
  for (let c = 3; c <= 37; c++) tf.getColumn(c).width = 11;
  tf.getColumn("AB").width = 26;
}
/* eslint-enable @typescript-eslint/no-explicit-any */
