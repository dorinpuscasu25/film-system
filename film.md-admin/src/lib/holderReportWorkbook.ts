/**
 * The holder report Excel on the client's recovery schema (spec §12–§13): the same 10 sheets and
 * formulas as DEMO-raport-titular-noiembrie-2026-v2-cu-formule.xlsx, filled with the period's data.
 * Every result is an Excel formula over the inputs (blue), so the client can check each cent; next
 * to them the "Valoare sistem" columns carry what the backend computed and flag any difference.
 */
import type { FinanceReportResponse, RecoveryHolder, RecoveryRow } from "./api";
import { triggerDownload } from "./adReport";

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
const HROWS = 30;      // holder rows prepared in "Parametri fiscali"
const FROWS = 60;      // film rows prepared
const CROWS_MIN = 200; // calculation rows prepared (at least)

const VAT_STATUS: Record<string, string> = { payer: "Plătitor", non_payer: "Neplătitor", not_applicable: "Neaplicabil" };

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
  const CROWS = Math.max(CROWS_MIN, rows.length + 20);
  const C_LAST = 1 + CROWS;
  const ccol = (letter: string) => `${CALC}!$${letter}$2:$${letter}$${C_LAST}`;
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
    ["Moneda raportului", report.summary.currency, undefined, `Motor de calcul ${recovery.parameters.calculation_version}`],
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
    "Sold reportat din perioadele precedente (MDL)", "Plăți efectuate în perioadă (MDL)", "Contract încetat\n(DA / NU)"], 1, 58);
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
      st?.previous_balance ?? 0, st?.paid_in_month ?? 0, st?.contract_ended ? "DA" : "NU",
    ] : Array(15).fill(null);
    values.forEach((v, j) => put(par, `${colLetter(j + 1)}${r}`, v, BLUE, ({ 5: PCT, 7: PCT, 10: MONEY, 11: "dd.mm.yyyy", 12: MONEY, 13: MONEY } as Record<number, string>)[j]));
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
    const contract = rows.find((row) => row.content_id === film.content_id && row.contract_reference)?.contract_reference ?? null;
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
  par.getCell(`A${F_LAST + 2}`).value = "Statutul fiscal nu se deduce: un câmp gol → calcul NEVALIDAT. Titularii nerezidenți (≠ RM) sunt NEVALIDAȚI până la validarea regimului (§17.E).";
  par.getCell(`A${F_LAST + 2}`).font = NOTE;
  widths(par, { A: 44, B: 24, C: 16, D: 16, E: 22, F: 14, G: 20, H: 14, I: 30, J: 28, K: 14, L: 14, M: 18, N: 14, O: 12 });

  // =========================================================== Calcul tranzacții
  const calc = wb.addWorksheet("Calcul tranzacții", { properties: { tabColor: { argb: NAVY } }, views: [{ showGridLines: false, state: "frozen", xSplit: 3, ySplit: 1 }] });
  const cols: Array<[string, string]> = [
    ["A", "Transaction ID"], ["B", "Film ID"], ["C", "Titular ID"], ["D", "Tip titular"], ["E", "Rezidență fiscală"], ["F", "Plătitor TVA"],
    ["G", "TVA deductibilă permisă"], ["H", "Regim vânzare"], ["I", "Preț tranzacție (P)"], ["J", "Bonus promoțional (B)"], ["K", "Rambursare monetară (R)"],
    ["L", "Valoare monetară netă (V)"], ["M", "Deduceri comerciale admise (D)"], ["N", "Bază brută fiscală TVA (BF)"], ["O", "Cota TVA vânzare"],
    ["P", "TVA colectată (TVAc)"], ["Q", "Cota titularului (CT)"], ["R", "TVA exclusă din BR"], ["S", "Baza de repartizare (BR)"],
    ["T", "Remunerația titularului (RT)"], ["U", "Cota TVA factură titular"], ["V", "TVA factura titularului (TVAt)"], ["W", "TVA deductibilă (TVAd)"],
    ["X", "Cota impozit reținut"], ["Y", "Impozit reținut (IR)"], ["Z", "Suma netă titular (ST)"], ["AA", "Partea contractuală agregator (RA)"],
    ["AB", "Rezultat agregator înainte de cheltuieli"], ["AC", "Validare calcul"], ["AD", "Data și ora tranzacției"], ["AE", "Titlul filmului"],
    ["AF", "Contract ID"], ["AG", "Canal de plată"], ["AH", "Statut decontare"], ["AI", "Statut tranzacție"], ["AJ", "Spectator (pseudonim)"],
    ["AK", "Comision efectiv magazin aplicații"], ["AL", "Cost efectiv conversie valutară"], ["AM", "Alte deduceri admise"], ["AN", "Ofertă / calitate"],
    ["AO", "BR — valoare sistem"], ["AP", "ST — valoare sistem"], ["AQ", "Verificare sistem ↔ Excel"],
  ];
  header(calc, 1, cols.map((c) => c[1]), 1, 58);
  const lk = (letter: string, r: number) => {
    const m = `MATCH($C${r},${H_ID},0)`;
    return `=IF($C${r}="","",IF(INDEX(${hcol(letter)},${m})="","",INDEX(${hcol(letter)},${m})))`;
  };
  const money = new Set(["I", "J", "K", "L", "M", "N", "P", "R", "S", "T", "V", "W", "Y", "Z", "AA", "AB", "AK", "AL", "AM", "AO", "AP"]);
  const pct = new Set(["O", "Q", "U", "X"]);
  for (let i = 0; i < CROWS; i++) {
    const r = 2 + i;
    const d = rows[i];
    const fm = `MATCH($B${r},${fcol("A")},0)`;
    const hm = `MATCH($C${r},${H_ID},0)`;
    const formulas: Record<string, string> = {
      C: `=IF($B${r}="","",INDEX(${fcol("C")},${fm}))`,
      D: lk("C", r), E: lk("D", r),
      F: `=IF($C${r}="","",IF(INDEX(${hcol("E")},${hm})="","",IF(INDEX(${hcol("E")},${hm})="Plătitor","DA","NU")))`,
      G: lk("G", r),
      L: `=I${r}-J${r}-K${r}`, M: `=AK${r}+AL${r}+AM${r}`,
      N: `=I${r}-K${r}-IF(${P_BONUS}="DA",0,J${r})`,
      O: `=IF(H${r}="RM",${P_VAT},IF(H${r}="EXPORT",0,""))`,
      P: `=ROUND(N${r}*O${r}/(1+O${r}),2)`,
      Q: `=IF($B${r}="","",INDEX(${fcol("E")},${fm}))`,
      R: `=IF(AND(D${r}="PJ",F${r}="DA",G${r}="DA"),0,P${r})`,
      S: `=L${r}-M${r}-R${r}`, T: `=ROUND(S${r}*Q${r},2)`,
      U: `=IF($C${r}="","",N(INDEX(${hcol("F")},${hm})))`,
      V: `=ROUND(T${r}*U${r}/(1+U${r}),2)`, W: `=IF(G${r}="DA",V${r},0)`,
      X: `=IF($C${r}="","",N(INDEX(${hcol("H")},${hm})))`,
      Y: `=ROUND(T${r}*X${r},2)`, Z: `=T${r}-Y${r}`, AA: `=S${r}-T${r}`, AB: `=L${r}-M${r}-T${r}-P${r}+W${r}`,
      AC: `=IF($A${r}="","",IF(OR(C${r}="",D${r}="",E${r}="",F${r}="",G${r}="",Q${r}=""),"NEVALIDAT: date fiscale lipsă",`
        + `IF(E${r}<>"RM","NEVALIDAT: titular nerezident",IF(AND(F${r}="DA",INDEX(${hcol("F")},${hm})=""),"NEVALIDAT: cota TVA factură lipsă",`
        + `IF(AND(D${r}="PF",F${r}="DA"),"NEVALIDAT: regim neacoperit (PF plătitor TVA)",IF(AND(G${r}="DA",F${r}<>"DA"),"NEVALIDAT: TVA deductibilă fără statut de plătitor",`
        + `IF(AND(H${r}<>"RM",H${r}<>"EXPORT"),"NEVALIDAT: regim vânzare lipsă",IF(L${r}<0,"NEVALIDAT: bonus + rambursare > preț","OK"))))))))`,
      AE: `=IF($B${r}="","",INDEX(${fcol("B")},${fm}))`,
      AF: `=IF($B${r}="","",INDEX(${fcol("D")},${fm}))`,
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
      AN: [d.offer, d.quality].filter(Boolean).join(" · ") || null, AO: d.distribution_base, AP: d.net,
    };
    cols.forEach(([col]) => {
      const ref = `${col}${r}`;
      const fmt = col === "AD" ? "dd.mm.yyyy hh:mm" : money.has(col) ? MONEY : pct.has(col) ? PCT : undefined;
      if (col in inputs) put(calc, ref, inputs[col], col === "AO" || col === "AP" ? { name: F, color: { argb: "FF64748B" } } : BLUE, fmt);
      else put(calc, ref, formulas[col], col === "Z" ? GREEN : ["J", "K", "M", "R"].includes(col) ? RED : BLACK, fmt);
    });
  }
  calc.addConditionalFormatting({ ref: `A2:AQ${C_LAST}`, rules: [{ type: "expression", priority: 1, formulae: [`LEFT($AC2,9)="NEVALIDAT"`], style: { fill: { type: "pattern", pattern: "solid", bgColor: { argb: "FFFDE2E2" } } } }] });
  calc.addConditionalFormatting({ ref: `AQ2:AQ${C_LAST}`, rules: [{ type: "expression", priority: 2, formulae: [`$AQ2="DIFERENȚĂ"`], style: { font: { color: { argb: "FFC00000" }, bold: true } } }] });
  for (let r = 2; r <= C_LAST; r++) {
    calc.getCell(`H${r}`).dataValidation = { type: "list", allowBlank: true, formulae: ['"RM,EXPORT"'] };
  }
  cols.forEach(([col]) => { calc.getColumn(col).width = 13; });
  widths(calc, { A: 11, B: 8, C: 9, AC: 34, AD: 16, AE: 18, AG: 22, AH: 20, AN: 20, AQ: 16 });

  // =========================================================== Titulari
  const tit = wb.addWorksheet("Titulari", { views: [{ showGridLines: false, state: "frozen", xSplit: 2, ySplit: 4 }] });
  title(tit, "Titulari — centralizare și situația decontărilor", "Formule SUMIFS din „Calcul tranzacții” (doar tranzacțiile validate) • decontări conform art. 6.29 și 6.34");
  header(tit, 4, ["Titular ID", "Denumire", "Tip", "Rezidență", "Statut TVA", "Filme", "Achiziții", "Valoarea achizițiilor", "Baza de repartizare",
    "Remunerația titularului (RT)", "din care TVA factură (TVAt)", "TVA deductibilă (TVAd)", "Impozit reținut (IR)", "Suma netă cuvenită (ST)",
    "Partea agregatorului (RA)", "Rezultat agregator", "Tranzacții nevalidate", "Sold reportat precedent", "Plăți efectuate", "Total acumulat",
    "din care în curs de decontare", "Exigibil (decontat)", "Prag minim", "Contract încetat", "DISPONIBIL PENTRU PLATĂ", "Sold reportat final"], 1, 58);
  const T_FIRST = 5, T_LAST = T_FIRST + HROWS - 1;
  for (let i = 0; i < HROWS; i++) {
    const r = T_FIRST + i, pr = H_FIRST + i;
    const by = `${ccol("C")},$A${r}`;
    const s = (col: string) => `=IF($A${r}="","",SUMIFS(${ccol(col)},${by},${OK}))`;
    const row: Record<string, string> = {
      A: `=IF(${PAR}!$A$${pr}="","",${PAR}!$A$${pr})`, B: `=IF($A${r}="","",${PAR}!$B$${pr})`, C: `=IF($A${r}="","",${PAR}!$C$${pr})`,
      D: `=IF($A${r}="","",${PAR}!$D$${pr})`, E: `=IF($A${r}="","",IF(${PAR}!$E$${pr}="","NECOMPLETAT",${PAR}!$E$${pr}))`,
      F: `=IF($A${r}="","",COUNTIFS(${fcol("C")},$A${r}))`, G: `=IF($A${r}="","",COUNTIFS(${by}))`, H: `=IF($A${r}="","",SUMIFS(${ccol("I")},${by}))`,
      I: s("S"), J: s("T"), K: s("V"), L: s("W"), M: s("Y"), N: s("Z"), O: s("AA"), P: s("AB"),
      Q: `=IF($A${r}="","",COUNTIFS(${by},${ccol("AC")},"NEVALIDAT*"))`,
      R: `=IF($A${r}="","",N(${PAR}!$M$${pr}))`, S: `=IF($A${r}="","",N(${PAR}!$N$${pr}))`, T: `=IF($A${r}="","",R${r}+N${r}-S${r})`,
      U: `=IF($A${r}="","",SUMIFS(${ccol("Z")},${by},${OK},${ccol("AH")},"În curs de decontare"))`, V: `=IF($A${r}="","",T${r}-U${r})`,
      W: `=IF($A${r}="","",IF(${PAR}!$K$${pr}="",${P_MIN},${PAR}!$K$${pr}))`, X: `=IF($A${r}="","",IF(${PAR}!$O$${pr}="","NU",${PAR}!$O$${pr}))`,
      Y: `=IF($A${r}="","",IF(Q${r}>0,0,IF(OR(X${r}="DA",V${r}>=W${r}),MAX(0,V${r}),0)))`, Z: `=IF($A${r}="","",T${r}-Y${r})`,
    };
    "ABCDEFGHIJKLMNOPQRSTUVWXYZ".split("").forEach((col) => put(tit, `${col}${r}`, row[col], col === "N" || col === "Y" ? GREEN : col === "M" || col === "Q" ? RED : BLACK, "HIJKLMNOPRSTUVWYZ".includes(col) ? MONEY : undefined));
  }
  const T_TOT = T_LAST + 1;
  put(tit, `A${T_TOT}`, "TOTAL", BOLD, undefined, { fill: TOT_FILL });
  "GHIJKLMNOPQRSTUVYZ".split("").forEach((col) => put(tit, `${col}${T_TOT}`, `=SUM(${col}${T_FIRST}:${col}${T_LAST})`, BOLD, "GQ".includes(col) ? undefined : MONEY, { fill: TOT_FILL }));
  widths(tit, { A: 10, B: 22, C: 6, D: 10, E: 14 });
  "FGHIJKLMNOPQRSTUVWXYZ".split("").forEach((col) => { tit.getColumn(col).width = 13; });

  // =========================================================== Rezumat
  const rez = wb.addWorksheet("Rezumat", { views: [{ showGridLines: false }] });
  title(rez, "Raportul filmelor tale", "Filmoteca.md • raport lunar al titularului (art. 6.27) • valorile sunt formule din „Calcul tranzacții”");
  put(rez, "A4", "Titular ID (alegeți din listă)", BOLD, undefined, { fill: SEC_FILL });
  put(rez, "B4", holders[0] ? holderCode(holders[0]) : "", { name: F, color: { argb: "FF0000FF" }, bold: true, size: 12 }, undefined, { fill: fill("FFFFF7D6") });
  rez.getCell("B4").dataValidation = { type: "list", allowBlank: false, formulae: [`${PAR}!$A$${H_FIRST}:$A$${H_FIRST + Math.max(0, holders.length - 1)}`] };
  rez.getCell("C4").value = holders.length > 1 ? "← alegeți alt titular: tot raportul se recalculează" : ""; rez.getCell("C4").font = NOTE;
  const hm = `MATCH($B$4,${H_ID},0)`;
  const tm = `MATCH($B$4,Titulari!$A$${T_FIRST}:$A$${T_LAST},0)`;
  const tval = (col: string) => `INDEX(Titulari!$${col}$${T_FIRST}:$${col}$${T_LAST},${tm})`;
  const selSum = (col: string, extra = "") => `SUMIFS(${ccol(col)},${ccol("C")},$B$4,${OK}${extra})`;

  let r = 6;
  const section = (label: string, withMoney = true) => {
    put(rez, `A${r}`, label, HDR, undefined, { fill: HDR_FILL });
    put(rez, `B${r}`, withMoney ? "MDL" : "", HDR, undefined, { fill: HDR_FILL, align: { horizontal: "center" } });
    put(rez, `C${r}`, withMoney ? "Ce înseamnă" : "", HDR, undefined, { fill: HDR_FILL });
    r++;
  };
  const line = (label: string, formula: string, note: string | null, kind: "text" | "money" | "int" | "key" | "status" | "minus" | "sub" | "info" = "money") => {
    put(rez, `A${r}`, label, ["key", "status", "sub"].includes(kind) ? BOLD : BLACK);
    put(rez, `B${r}`, formula, kind === "key" ? GREEN : kind === "minus" ? RED : BLACK, ["money", "key", "minus", "sub", "info"].includes(kind) ? MONEY : kind === "int" ? "0" : undefined,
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
  line("Statut TVA", `=IF(INDEX(${hcol("E")},${hm})="","NECOMPLETAT — calcul nevalidat",IF(INDEX(${hcol("E")},${hm})="Plătitor","Plătitor TVA"&IF(INDEX(${hcol("G")},${hm})="DA"," (TVA deductibilă pentru agregator)"," (TVA nedeductibilă pentru agregator)"),IF(INDEX(${hcol("E")},${hm})="Neplătitor","Neplătitor TVA","Neaplicabil (persoană fizică)")))`, null, "text");
  line("Perioada raportată", `=TEXT(${P_FROM},"dd.mm.yyyy")&" – "&TEXT(${P_TO},"dd.mm.yyyy")`, null, "text");
  line("Moneda raportului", `=${P_CUR}`, null, "text");
  line("Starea calculului", `=IF(${tval("Q")}>0,"NEVALIDAT: "&IF(${tval("Q")}=1,"1 tranzacție așteaptă",${tval("Q")}&" tranzacții așteaptă")&" date fiscale","Validat — toate tranzacțiile au date fiscale complete")`, null, "status");
  r++;
  section("Indicatori principali");
  const kpiTotal = line("Valoarea totală a achizițiilor", `=SUMIFS(${ccol("I")},${ccol("C")},$B$4)`, "Prețul tuturor cumpărărilor filmelor tale, inclusiv partea plătită cu bonus. Nu este egală cu banii încasați.");
  line("Numărul achizițiilor", `=COUNTIFS(${ccol("C")},$B$4)`, "De câte ori au fost cumpărate sau închiriate filmele tale.", "int");
  line("Numărul spectatorilor", `=SUMPRODUCT((${ccol("C")}=$B$4)/(COUNTIFS(${ccol("C")},${ccol("C")},${ccol("AJ")},${ccol("AJ")})+(${ccol("C")}<>$B$4)))`, "Persoane diferite (fără date personale).", "int");
  line("Numărul filmelor vândute", `=SUMPRODUCT((${fcol("A")}<>"")*(COUNTIFS(${ccol("B")},${fcol("A")},${ccol("C")},$B$4)>0))`, null, "int");
  const kpiRt = line("Remunerația calculată a titularului", "", "Partea ta din baza de repartizare, inclusiv TVA din factura ta, dacă ești plătitor TVA.");
  const kpiSt = line("Suma netă cuvenită titularului", "", "Remunerația minus impozitul reținut la sursă.", "key");
  const kpiAv = line("Suma disponibilă pentru plată", "", "Suma care se poate vira acum, după prag și decontări.", "key");
  const kpiCarry = line("Sold reportat", "", "Rămâne în contul tău și se adaugă la luna următoare.");
  r++;
  section("De la vânzări la remunerația ta");
  const wRm = line("   Vânzări în Republica Moldova", `=${selSum("I", `,${ccol("H")},"RM"`)}`, "informativ: valoarea achizițiilor livrate în RM", "info");
  const wEx = line("   Vânzări clasificate fiscal ca export", `=${selSum("I", `,${ccol("H")},"EXPORT"`)}`, "informativ: livrare în afara RM — TVA 0%", "info");
  const wP = line("1. Valoarea totală a achizițiilor (P)", `=${selSum("I")}`, "prețul tuturor cumpărărilor validate", "money");
  const wB = line("2. Bonusuri promoționale utilizate (B)", `=-${selSum("J")}`, "credit gratuit oferit de Filmoteca.md — nu sunt bani încasați", "minus");
  const wR = line("3. Rambursări monetare (R)", `=-${selSum("K")}`, "bani întorși spectatorilor pentru cumpărări anulate", "minus");
  const wV = line("4. Valoarea monetară netă (V = P − B − R)", `=${selSum("L")}`, "banii încasați efectiv pentru filmele tale", "sub");
  const wD = line("5. Deduceri comerciale admise (D)", `=-${selSum("M")}`, "comisionul efectiv App Store / Google Play + conversie; comisioanele bancare NU se scad", "minus");
  line("6. TVA colectată din vânzări (informativ)", `=${selSum("P")}`, "TVA datorată statului din vânzările în RM; la export 0", "info");
  const wX = line("7. TVA exclusă din baza de repartizare", `=-${selSum("R")}`, "0 pentru PJ plătitor TVA cu TVA deductibilă; altfel egală cu TVA colectată", "minus");
  const wBr = line("8. BAZA DE REPARTIZARE (BR = V − D − TVA exclusă)", `=${selSum("S")}`, "suma care se împarte între tine și platformă", "sub");
  line("9. Cota contractuală a titularului", `=IF(COUNTIFS(${ccol("C")},$B$4,${OK})=0,"",IF(_xlfn.MINIFS(${ccol("Q")},${ccol("C")},$B$4,${OK})=_xlfn.MAXIFS(${ccol("Q")},${ccol("C")},$B$4,${OK}),TEXT(_xlfn.MINIFS(${ccol("Q")},${ccol("C")},$B$4,${OK}),"0%"),"diferă pe filme"))`, "din contractul fiecărui film", "text");
  const wRt = line("10. REMUNERAȚIA TOTALĂ A TITULARULUI (RT = BR × CT)", `=${selSum("T")}`, "partea ta", "sub");
  line("11.    din care TVA aferentă facturii tale (TVAt)", `=${selSum("V")}`, "inclusă în remunerație, nu se adaugă peste ea; 0 dacă nu ești plătitor TVA", "info");
  const wIr = line("12. Impozit reținut la sursă (IR)", `=-${selSum("Y")}`, "12% pentru persoane fizice; se virează la buget în numele tău", "minus");
  const wSt = line("13. SUMA NETĂ CUVENITĂ TITULARULUI (ST = RT − IR)", `=${selSum("Z")}`, null, "key");
  r++;
  put(rez, `A${r}`, "Verificări de reconciliere", HDR, undefined, { fill: HDR_FILL }); put(rez, `B${r}`, "Rezultat", HDR, undefined, { fill: HDR_FILL }); put(rez, `C${r}`, "Regula verificată", HDR, undefined, { fill: HDR_FILL }); r++;
  const checkFirst = r;
  ([
    ["RM + export = total achiziții", `=IF(ROUND(B${wRm}+B${wEx}-B${wP},2)=0,"OK","EROARE")`],
    ["V = P − B − R", `=IF(ROUND(B${wP}+B${wB}+B${wR}-B${wV},2)=0,"OK","EROARE")`],
    ["BR = V − D − TVA exclusă", `=IF(ROUND(B${wV}+B${wD}+B${wX}-B${wBr},2)=0,"OK","EROARE")`],
    ["ST = RT − IR", `=IF(ROUND(B${wRt}+B${wIr}-B${wSt},2)=0,"OK","EROARE")`],
    ["ST = totalul titularului din „Pe filme”", `=IF(ROUND(B${wSt}-SUMIFS('Pe filme'!$P$5:$P$${4 + FROWS},'Pe filme'!$C$5:$C$${4 + FROWS},$B$4),2)=0,"OK","EROARE")`],
    ["ST = rândul titularului din „Titulari”", `=IF(ROUND(B${wSt}-${tval("N")},2)=0,"OK","EROARE")`],
    ["Excel = valorile calculate de sistem", `=IF(COUNTIFS(${ccol("C")},$B$4,${ccol("AQ")},"DIFERENȚĂ")=0,"OK","EROARE")`],
  ] as Array<[string, string]>).forEach(([label, formula]) => { put(rez, `A${r}`, label); put(rez, `B${r}`, formula, BOLD, undefined, { align: { horizontal: "center" } }); r++; });
  const checkLast = r - 1;
  rez.addConditionalFormatting({ ref: `B${checkFirst}:B${checkLast}`, rules: [
    { type: "expression", priority: 1, formulae: [`B${checkFirst}="OK"`], style: { font: { color: { argb: "FF008000" }, bold: true } } },
    { type: "expression", priority: 2, formulae: [`B${checkFirst}<>"OK"`], style: { font: { color: { argb: "FFC00000" }, bold: true } } },
  ] });
  r++;
  section("Situația decontărilor");
  line("Sold reportat din perioadele precedente", `=${tval("R")}`, "sume cuvenite neplătite încă (sub prag sau nedecontate)");
  line("Remunerația netă aferentă perioadei curente", `=B${wSt}`, "pasul 13");
  line("Plăți efectuate în perioadă", `=-${tval("S")}`, null, "minus");
  line("Total acumulat", `=${tval("T")}`, null, "sub");
  line("   din care în curs de decontare de la intermediari", `=-${tval("U")}`, "ex. App Store: devine disponibil după încasarea de la Apple", "minus");
  line("Prag minim de plată", `=${tval("W")}`, "art. 6.34; sub prag, suma se reportează");
  const avRow = line("DISPONIBIL PENTRU PLATĂ", `=${tval("Y")}`, "se virează până la data de 20 a lunii următoare, după primirea documentelor fiscale", "key");
  const carryRow = line("Sold reportat în perioada următoare", `=${tval("Z")}`, null);
  rez.getCell(`B${kpiRt}`).value = { formula: `B${wRt}` };
  rez.getCell(`B${kpiSt}`).value = { formula: `B${wSt}` };
  rez.getCell(`B${kpiAv}`).value = { formula: `B${avRow}` };
  rez.getCell(`B${kpiCarry}`).value = { formula: `B${carryRow}` };
  r++;
  ["Comisioanele bancare (Visa, Mastercard, MIA, Apple Pay, Google Pay) și costurile tehnice sunt suportate de Filmoteca.md din partea sa — nu se scad din partea ta.",
    "Raportul se transmite lunar, până la data de 8 a lunii următoare; plata — până la data de 20, dacă suma disponibilă depășește pragul minim."]
    .forEach((text) => { rez.getCell(`A${r}`).value = text; rez.getCell(`A${r}`).font = NOTE; r++; });
  widths(rez, { A: 58, B: 22, C: 80 });

  // =========================================================== Pe filme
  const pf = wb.addWorksheet("Pe filme", { views: [{ showGridLines: false }] });
  title(pf, "Vânzări pe filme", "Formule SUMIFS din „Calcul tranzacții” • sumele financiare includ doar tranzacțiile validate");
  header(pf, 4, ["Film ID", "Titlul filmului", "Titular ID", "Cota contractuală", "Achiziții", "Valoarea achizițiilor", "Vânzări în RM", "Vânzări export",
    "Bonusuri și rambursări", "Deduceri comerciale admise", "Baza de repartizare", "Remunerația titularului", "TVA inclusă în remunerație", "Impozit reținut",
    "Partea agregatorului", "Suma netă cuvenită titularului", "Tranzacții nevalidate"], 1, 48);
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
  header(pz, 4, ["Data", "Ziua", "Achiziții", "Valoarea achizițiilor", "Suma netă cuvenită"]);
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
    ["Unde a fost livrat serviciul", "H", [["RM", "Republica Moldova"], ["EXPORT", "Export (în afara RM)"]]],
    ["Cum au plătit spectatorii", "AG", channels.map((c) => [c, c])],
    ["Statutul decontării", "AH", [["Decontat", "Decontat (bani încasați)"], ["În curs de decontare", "În curs de decontare"]]],
  ];
  let cr = 4;
  blocks.forEach(([name, col, items]) => {
    header(cs, cr, [name, "Achiziții", "Valoarea achizițiilor", "Bonus", "Deduceri admise (magazin + conversie)", "Baza de repartizare", "Suma netă cuvenită"], 1, 36);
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
  cs.getCell(`A${cr - 1}`).value = "Apple Pay ≠ App Store și Google Pay ≠ Google Play: Apple Pay / Google Pay sunt plăți cu cardul (comision bancar, nu se scade); App Store / Google Play rețin un comision de magazin, care se scade la valoarea efectivă.";
  cs.getCell(`A${cr - 1}`).font = NOTE;
  widths(cs, { A: 34, B: 11, C: 18, D: 12, E: 20, F: 18, G: 18 });

  // =========================================================== Lista vânzărilor
  const lv = wb.addWorksheet("Lista vânzărilor", { views: [{ showGridLines: false }] });
  title(lv, "Lista vânzărilor", "Fără date personale ale spectatorilor • fiecare rând = un rând din „Calcul tranzacții”");
  const lmap: Array<[string, string, string | undefined]> = [["Data", "AD", "dd.mm.yyyy hh:mm"], ["Transaction ID", "A", undefined], ["Film", "AE", undefined], ["Titular ID", "C", undefined],
    ["Regim", "H", undefined], ["Canal de plată", "AG", undefined], ["Preț", "I", MONEY], ["Bonus", "J", MONEY], ["Rambursare", "K", MONEY], ["Deduceri admise", "M", MONEY],
    ["TVA colectată", "P", MONEY], ["Baza de repartizare", "S", MONEY], ["Cota", "Q", PCT], ["Remunerație", "T", MONEY], ["Impozit reținut", "Y", MONEY], ["Suma netă", "Z", MONEY],
    ["Statut", "AI", undefined], ["Decontare", "AH", undefined], ["Validare", "AC", undefined]];
  header(lv, 4, lmap.map((m) => m[0]), 1, 36);
  rows.forEach((_, i) => {
    const rr = 5 + i;
    lmap.forEach(([, src, fmt], j) => put(lv, `${colLetter(j + 1)}${rr}`, `=${CALC}!${src}${2 + i}`, src === "Z" ? GREEN : ["J", "K", "M", "Y"].includes(src) ? RED : BLACK, fmt));
  });
  const LV_TOT = 5 + rows.length;
  put(lv, `A${LV_TOT}`, "TOTAL", BOLD, undefined, { fill: TOT_FILL });
  lmap.forEach(([, , fmt], j) => { if (fmt === MONEY) put(lv, `${colLetter(j + 1)}${LV_TOT}`, `=SUM(${colLetter(j + 1)}5:${colLetter(j + 1)}${LV_TOT - 1})`, BOLD, MONEY, { fill: TOT_FILL }); });
  widths(lv, { A: 16, B: 11, C: 18, D: 9, E: 9, F: 20, Q: 11, R: 18, S: 30 });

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
    ["Valoarea totală a achizițiilor (P)", "Prețul tuturor cumpărărilor filmelor tale, cu TVA inclus, inclusiv partea plătită cu bonus."],
    ["Bonus promoțional (B)", "Credit oferit gratuit de Filmoteca.md. Nu este venit monetar și nu se împarte (art. 6.4)."],
    ["Rambursare monetară (R)", "Bani întorși spectatorului. Tranzacția rambursată se regularizează: remunerația devine 0."],
    ["Valoare monetară netă (V)", "V = P − B − R: banii încasați efectiv."],
    ["Deduceri comerciale admise (D)", "Comisionul efectiv al App Store / Google Play + costul de conversie + alte deduceri din contract. Comisioanele bancare (Visa, Mastercard, MIA, Apple Pay, Google Pay, PayNet) NU se deduc."],
    ["Bază brută fiscală (BF)", "Baza pe care se calculează TVA la vânzare: P − R − B (bonusul exclus, dacă parametrul este NU)."],
    ["TVA colectată (TVAc)", "TVAc = BF × cota / (1 + cota). La 120 MDL cu TVA 20% inclusă: 20 MDL. La export: 0."],
    ["TVA exclusă din BR", "0 pentru PJ plătitor TVA cu TVA deductibilă pentru agregator; în celelalte cazuri = TVAc."],
    ["Baza de repartizare (BR)", "BR = V − D − TVA exclusă. Se împarte între titular și agregator."],
    ["Remunerația titularului (RT)", "RT = BR × CT. Pentru titularul plătitor TVA include TVA din factura lui (nu se adaugă peste)."],
    ["TVA factura titularului (TVAt)", "TVAt = RT × cota / (1 + cota). 0 pentru neplătitori."],
    ["TVA deductibilă (TVAd)", "TVAd = TVAt dacă e deductibilă pentru agregator, altfel 0. Estimată până la primirea facturii fiscale."],
    ["Impozit reținut la sursă (IR)", "IR = RT × cota (12% pentru PF rezidentă). Se virează la buget în numele titularului."],
    ["Suma netă cuvenită (ST)", "ST = RT − IR."],
    ["Partea contractuală a agregatorului (RA)", "RA = BR − RT. Nu este profitul net al agregatorului."],
    ["Disponibil pentru plată", "Sold precedent + suma netă curentă − plăți − sume în curs de decontare, dacă depășește pragul minim sau contractul a încetat."],
    ["Valoare sistem", "Coloanele AO–AP din „Calcul tranzacții” arată ce a calculat sistemul; AQ semnalează orice diferență față de formulele Excel."],
  ]);
  table(["Regulă de calcul", "Cum se aplică"], [
    ["Rotunjire", "2 zecimale, jumătate în sus (ROUND), pe tranzacție, după fiecare înmulțire sau împărțire. Totalurile sunt sume ale valorilor rotunjite. Sistemul folosește aceeași regulă, în aritmetică zecimală."],
    ["Tranzacții nevalidate", "Dacă lipsesc date fiscale obligatorii, rândul e marcat „NEVALIDAT” (roșu) și nu intră în totalurile financiare și nici în suma de plată."],
    ["Rapoarte închise", "O lună închisă nu se modifică. O corecție ulterioară (ex. retur) apare ca regularizare în luna în care are loc."],
  ]);
  table(["Culoare", "Semnificație"], [["Albastru", "date de intrare și parametri modificabili"], ["Negru", "rezultate calculate prin formule"], ["Verde", "sume nete cuvenite titularului"], ["Roșu", "deduceri, rambursări, impozite și erori"]]);
  widths(ex, { A: 42, B: 120 });

  // =========================================================== Teste fiscale (same as the validated DEMO)
  addTestsSheet(wb, P_VAT, P_BONUS, { ccol, OK, T_TOT, PF_TOT, LV_TOT, checkFirst, checkLast });

  wb.views = [{ activeTab: 0 }] as any;
  const order = ["Rezumat", "Pe filme", "Titulari", "Pe zile", "Cum s-a vândut", "Lista vânzărilor", "Explicații", "Parametri fiscali", "Calcul tranzacții", "Teste fiscale"];
  // exceljs writes the sheets in orderNo order (spec §13: the seven report sheets first, then the three new ones).
  order.forEach((name, index) => { const ws = wb.getWorksheet(name); if (ws) (ws as any).orderNo = index; });

  const holderPart = holders.length === 1 ? `-${holderCode(holders[0])}` : "";
  const buffer = (await wb.xlsx.writeBuffer()) as ArrayBuffer;
  return { buffer, fileName: `raport-titular${holderPart}-${report.period.from}-${report.period.to}.xlsx` };
}

/** The six scenarios, scenario D, TEST 1–6 and §15, the threshold test and the reconciliation checks. */
function addTestsSheet(wb: any, P_VAT: string, P_BONUS: string, ctx: { ccol: (l: string) => string; OK: string; T_TOT: number; PF_TOT: number; LV_TOT: number; checkFirst: number; checkLast: number }) {
  const tf = wb.addWorksheet("Teste fiscale", { properties: { tabColor: { argb: "FF008000" } }, views: [{ showGridLines: false, state: "frozen", xSplit: 2, ySplit: 4 }] });
  title(tf, "Teste fiscale — cele șase scenarii și testele suplimentare (spec. §10–§11)", "Aceleași formule ca în „Calcul tranzacții” • albastru = date de test • „Așteptat” = valorile din specificație");
  header(tf, 4, ["Test", "Descriere", "Tip", "Rezidență", "Plătitor TVA", "TVA deductibilă", "Regim", "P", "B", "R", "V", "D", "BF", "Cota TVA", "TVAc", "CT", "TVA exclusă", "BR", "RT",
    "Cota TVA factură", "TVAt", "TVAd", "Cota IR", "IR", "ST", "RA", "Rezultat agregator", "Validare", "Așteptat BR", "Așteptat RT", "Așteptat TVAt", "Așteptat IR", "Așteptat ST",
    "Așteptat RA", "Așteptat TVAd", "Așteptat rezultat agregator", "REZULTAT"], 1, 40);
  const tests: Array<[string, string, string, string, string | null, string | null, string, number, number, number, number, number, number, number, number[] | "NEVALIDAT"]> = [
    ["S1", "RM • PJ plătitor TVA, TVA deductibilă", "PJ", "RM", "DA", "DA", "RM", 120, 0, 0, 0, 0.5, 0.2, 0, [120, 60, 10, 0, 60, 60, 10, 50]],
    ["S2", "RM • PJ neplătitor TVA", "PJ", "RM", "NU", "NU", "RM", 120, 0, 0, 0, 0.5, 0, 0, [100, 50, 0, 0, 50, 50, 0, 50]],
    ["S3", "RM • PF rezidentă, reținere 12%", "PF", "RM", "NU", "NU", "RM", 120, 0, 0, 0, 0.5, 0, 0.12, [100, 50, 0, 6, 44, 50, 0, 50]],
    ["S4", "Export • PJ plătitor TVA, TVA deductibilă", "PJ", "RM", "DA", "DA", "EXPORT", 120, 0, 0, 0, 0.5, 0.2, 0, [120, 60, 10, 0, 60, 60, 10, 70]],
    ["S5", "Export • PJ neplătitor TVA", "PJ", "RM", "NU", "NU", "EXPORT", 120, 0, 0, 0, 0.5, 0, 0, [120, 60, 0, 0, 60, 60, 0, 60]],
    ["S6", "Export • PF rezidentă, reținere 12%", "PF", "RM", "NU", "NU", "EXPORT", 120, 0, 0, 0, 0.5, 0, 0.12, [120, 60, 0, 7.2, 52.8, 60, 0, 60]],
    ["S-D", "RM • PJ plătitor TVA, TVA nedeductibilă (§8.5.D)", "PJ", "RM", "DA", "NU", "RM", 120, 0, 0, 0, 0.5, 0.2, 0, [100, 50, 8.33, 0, 50, 50, 0, 50]],
    ["TEST 1", "Cotă 40% • RM • PJ neplătitor TVA", "PJ", "RM", "NU", "NU", "RM", 120, 0, 0, 0, 0.4, 0, 0, [100, 40, 0, 0, 40, 60, 0, 60]],
    ["TEST 2", "Deduceri admise 36 • export • PJ neplătitor", "PJ", "RM", "NU", "NU", "EXPORT", 120, 0, 0, 36, 0.5, 0, 0, [84, 42, 0, 0, 42, 42, 0, 42]],
    ["TEST 3", "Comision bancar 3 (NU se deduce) • RM • PJ neplătitor", "PJ", "RM", "NU", "NU", "RM", 120, 0, 0, 0, 0.5, 0, 0, [100, 50, 0, 0, 50, 50, 0, 50]],
    ["TEST 4", "Rambursare integrală 120 • RM • PJ neplătitor", "PJ", "RM", "NU", "NU", "RM", 120, 0, 120, 0, 0.5, 0, 0, [0, 0, 0, 0, 0, 0, 0, 0]],
    ["TEST 6", "Statut TVA necompletat • PJ", "PJ", "RM", null, null, "RM", 120, 0, 0, 0, 0.5, 0, 0, "NEVALIDAT"],
    ["§15 a", "Exemplu §15 • vânzări RM 7.200 • PJ plătitor TVA", "PJ", "RM", "DA", "DA", "RM", 7200, 0, 0, 0, 0.5, 0.2, 0, [7200, 3600, 600, 0, 3600, 3600, 600, 3000]],
    ["§15 b", "Exemplu §15 • export 4.800 • PJ plătitor TVA", "PJ", "RM", "DA", "DA", "EXPORT", 4800, 0, 0, 0, 0.5, 0.2, 0, [4800, 2400, 400, 0, 2400, 2400, 400, 2800]],
  ];
  tests.forEach((t, i) => {
    const r = 5 + i;
    const [id, desc, typ, res, vp, ded, reg, P, B, R, D, CT, UV, XR, exp] = t;
    const vals: Record<string, unknown> = { A: id, B: desc, C: typ, D: res, E: vp, F: ded, G: reg, H: P, I: B, J: R, L: D, P: CT, T: UV, W: XR };
    const f: Record<string, string> = {
      K: `=H${r}-I${r}-J${r}`, M: `=H${r}-J${r}-IF(${P_BONUS}="DA",0,I${r})`, N: `=IF(G${r}="RM",${P_VAT},IF(G${r}="EXPORT",0,""))`, O: `=ROUND(M${r}*N${r}/(1+N${r}),2)`,
      Q: `=IF(AND(C${r}="PJ",E${r}="DA",F${r}="DA"),0,O${r})`, R: `=K${r}-L${r}-Q${r}`, S: `=ROUND(R${r}*P${r},2)`, U: `=ROUND(S${r}*T${r}/(1+T${r}),2)`,
      V: `=IF(F${r}="DA",U${r},0)`, X: `=ROUND(S${r}*W${r},2)`, Y: `=S${r}-X${r}`, Z: `=R${r}-S${r}`, AA: `=K${r}-L${r}-S${r}-O${r}+V${r}`,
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
  let r = TEST_LAST + 3;
  tf.getCell(`A${r}`).value = "TEST 5 — prag minim de plată (art. 6.34) • aceleași formule ca în „Titulari”"; tf.getCell(`A${r}`).font = { name: F, bold: true, size: 12, color: { argb: NAVY } };
  header(tf, r + 1, ["Luna", "Sold precedent", "Remunerație netă curentă", "Plăți efectuate", "În curs de decontare", "Total acumulat", "Exigibil", "Prag", "Contract încetat", "DISPONIBIL", "Sold reportat", "Așteptat disponibil", "Așteptat sold", "REZULTAT"], 1, 40);
  const months: Array<[string, number | null, number, number, number, number, string, number, number]> = [
    ["Luna 1", 0, 850, 0, 0, 1000, "NU", 0, 850], ["Luna 2", null, 200, 0, 0, 1000, "NU", 1050, 0], ["Ex. §14.5", 300, 800, 0, 0, 1000, "NU", 1100, 0], ["Încetare contract", 0, 400, 0, 0, 1000, "DA", 400, 0],
  ];
  const T5_FIRST = r + 2;
  months.forEach(([lbl, sp, rc, pe, ic, prag, done, eav, esold], i) => {
    const rr = T5_FIRST + i;
    put(tf, `A${rr}`, lbl, BOLD); put(tf, `B${rr}`, sp === null ? `=K${rr - 1}` : sp, sp === null ? BLACK : BLUE, MONEY);
    put(tf, `C${rr}`, rc, BLUE, MONEY); put(tf, `D${rr}`, pe, BLUE, MONEY); put(tf, `E${rr}`, ic, BLUE, MONEY);
    put(tf, `F${rr}`, `=B${rr}+C${rr}-D${rr}`, BLACK, MONEY); put(tf, `G${rr}`, `=F${rr}-E${rr}`, BLACK, MONEY); put(tf, `H${rr}`, prag, BLUE, MONEY); put(tf, `I${rr}`, done, BLUE);
    put(tf, `J${rr}`, `=IF(OR(I${rr}="DA",G${rr}>=H${rr}),MAX(0,G${rr}),0)`, GREEN, MONEY); put(tf, `K${rr}`, `=F${rr}-J${rr}`, BLACK, MONEY);
    put(tf, `L${rr}`, eav, BLUE, MONEY); put(tf, `M${rr}`, esold, BLUE, MONEY);
    put(tf, `N${rr}`, `=IF(AND(ROUND(J${rr}-L${rr},2)=0,ROUND(K${rr}-M${rr},2)=0),"PASS","FAIL")`, BOLD);
  });
  const T5_LAST = T5_FIRST + months.length - 1;
  r = T5_LAST + 3;
  tf.getCell(`A${r}`).value = "Reconcilierea datelor (tranzacții ↔ filme ↔ titulari ↔ listă ↔ sistem)"; tf.getCell(`A${r}`).font = { name: F, bold: true, size: 12, color: { argb: NAVY } };
  header(tf, r + 1, ["Verificare", "Regula", "Valoare A", "Valoare B", "REZULTAT"], 1, 30);
  const { ccol, OK } = ctx;
  const recs: Array<[string, string, string, string]> = [
    ["R1", "Σ preț: Calcul = Pe filme", `=SUM(${ccol("I")})`, `='Pe filme'!F${ctx.PF_TOT}`],
    ["R2", "Σ preț: Calcul = Titulari", `=SUM(${ccol("I")})`, `=Titulari!H${ctx.T_TOT}`],
    ["R3", "Σ preț: Calcul = Lista vânzărilor", `=SUM(${ccol("I")})`, `='Lista vânzărilor'!G${ctx.LV_TOT}`],
    ["R4", "Σ BR validat: Calcul = Pe filme", `=SUMIFS(${ccol("S")},${OK})`, `='Pe filme'!K${ctx.PF_TOT}`],
    ["R5", "Σ ST validat: Pe filme = Titulari", `='Pe filme'!P${ctx.PF_TOT}`, `=Titulari!N${ctx.T_TOT}`],
    ["R6", "RT + RA = BR (tranzacții validate)", `=SUMIFS(${ccol("T")},${OK})+SUMIFS(${ccol("AA")},${OK})`, `=SUMIFS(${ccol("S")},${OK})`],
    ["R7", "Fiecare rând: V − D − TVA exclusă − BR = 0", `=SUMPRODUCT(ABS(${ccol("L")}-${ccol("M")}-${ccol("R")}-${ccol("S")}))`, "=0"],
    ["R8", "Fiecare rând: RT − IR − ST = 0", `=SUMPRODUCT(ABS(${ccol("T")}-${ccol("Y")}-${ccol("Z")}))`, "=0"],
    ["R9", "Disponibil + sold reportat = total acumulat", `=Titulari!Y${ctx.T_TOT}+Titulari!Z${ctx.T_TOT}`, `=Titulari!T${ctx.T_TOT}`],
    ["R10", "Σ ST validat Excel = Σ ST sistem", `=SUMIFS(${ccol("Z")},${OK})`, `=SUMIFS(${ccol("AP")},${OK})`],
    ["R11", "Rânduri cu diferență sistem ↔ Excel", `=COUNTIF(${ccol("AQ")},"DIFERENȚĂ")`, "=0"],
  ];
  const REC_FIRST = r + 2;
  recs.forEach(([id, rule, a, b], i) => {
    const rr = REC_FIRST + i;
    put(tf, `A${rr}`, id, BOLD); put(tf, `B${rr}`, rule); put(tf, `C${rr}`, a, BLACK, MONEY); put(tf, `D${rr}`, b, BLACK, MONEY);
    put(tf, `E${rr}`, `=IF(ROUND(C${rr}-D${rr},2)=0,"PASS","FAIL")`, BOLD);
  });
  const REC_LAST = REC_FIRST + recs.length - 1;
  const total = tests.length + months.length + recs.length;
  r = REC_LAST + 2;
  put(tf, `A${r}`, "TOATE TESTELE", { name: F, bold: true, size: 12, color: { argb: NAVY } }, undefined, { border: false });
  put(tf, `B${r}`, `=IF(COUNTIF(AK5:AK${TEST_LAST},"PASS")+COUNTIF(N${T5_FIRST}:N${T5_LAST},"PASS")+COUNTIF(E${REC_FIRST}:E${REC_LAST},"PASS")=${total},"TRECUTE (${total} din ${total})","EȘUATE: "&(${total}-COUNTIF(AK5:AK${TEST_LAST},"PASS")-COUNTIF(N${T5_FIRST}:N${T5_LAST},"PASS")-COUNTIF(E${REC_FIRST}:E${REC_LAST},"PASS")))`, { name: F, bold: true, size: 12 }, undefined, { border: false });
  [`AK5:AK${TEST_LAST}`, `N${T5_FIRST}:N${T5_LAST}`, `E${REC_FIRST}:E${REC_LAST}`].forEach((ref) => {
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
