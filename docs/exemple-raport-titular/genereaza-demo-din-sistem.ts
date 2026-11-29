/**
 * Builds the holder report Excel and PDF from a finance-report JSON, with the very code of the admin
 * (holderReportWorkbook.ts, financeReport.ts). Used for the DEMO "din sistem" files; see
 * genereaza-demo-din-sistem.sh.
 */
import { readFileSync, writeFileSync } from "node:fs";
import { buildHolderReportWorkbook } from "../../film.md-admin/src/lib/holderReportWorkbook";
import { createFinanceReportPdf } from "../../film.md-admin/src/lib/financeReport";

const [, , input, xlsxOut, pdfOut] = process.argv;
const report = JSON.parse(readFileSync(input, "utf8"));
const { buffer } = await buildHolderReportWorkbook(report);
writeFileSync(xlsxOut, Buffer.from(buffer));
if (pdfOut) {
  const pdf = await createFinanceReportPdf(report);
  writeFileSync(pdfOut, Buffer.from(await pdf.getBuffer()));
}
console.log(`${xlsxOut}${pdfOut ? ` + ${pdfOut}` : ""}`);
