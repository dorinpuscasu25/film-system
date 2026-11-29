"""Builds the FILMOTECA.md holder-report DEMO workbook with live formulas (spec §12–§13)."""
import sys
from datetime import datetime, date, timedelta

from openpyxl import Workbook
from openpyxl.styles import Alignment, Border, Font, PatternFill, Side
from openpyxl.formatting.rule import FormulaRule
from openpyxl.worksheet.datavalidation import DataValidation
from openpyxl.comments import Comment

OUT = sys.argv[1]

# ---------- styles ----------
NAVY = "17324D"
TEAL = "087E83"
F = "Arial"
BLUE = Font(name=F, color="0000FF")
BLACK = Font(name=F, color="000000")
GREEN = Font(name=F, color="008000", bold=True)
RED = Font(name=F, color="C00000")
BOLD = Font(name=F, bold=True)
TITLE = Font(name=F, bold=True, size=16, color=NAVY)
SUB = Font(name=F, italic=True, size=9, color="64748B")
NOTE = Font(name=F, size=9, color="64748B")
HDR = Font(name=F, bold=True, color="FFFFFF")
HDR_FILL = PatternFill("solid", fgColor=NAVY)
SEC_FILL = PatternFill("solid", fgColor="E8EEF4")
TOT_FILL = PatternFill("solid", fgColor="F1F5F9")
KEY_FILL = PatternFill("solid", fgColor="E7F6EC")
thin = Side(style="thin", color="CBD5E1")
BOX = Border(left=thin, right=thin, top=thin, bottom=thin)
MONEY = '#,##0.00;-#,##0.00;0.00'
PCT = '0%'
PCT1 = '0.0%'
WRAP = Alignment(wrap_text=True, vertical="top")
CENTER = Alignment(horizontal="center", vertical="center", wrap_text=True)

wb = Workbook()

CALC = "'Calcul tranzacții'"
PAR = "'Parametri fiscali'"
REZ = "Rezumat"


def put(ws, ref, value, font=BLACK, fmt=None, fill=None, align=None, border=True):
    c = ws[ref]
    c.value = value
    c.font = font
    if fmt:
        c.number_format = fmt
    if fill:
        c.fill = fill
    if align:
        c.alignment = align
    if border:
        c.border = BOX
    return c


def header_row(ws, row, labels, col=1, height=32):
    for i, label in enumerate(labels):
        c = ws.cell(row=row, column=col + i, value=label)
        c.font = HDR
        c.fill = HDR_FILL
        c.alignment = CENTER
        c.border = BOX
    ws.row_dimensions[row].height = height


def title(ws, text, sub):
    ws["A1"] = text
    ws["A1"].font = TITLE
    ws["A2"] = sub
    ws["A2"].font = SUB


def widths(ws, mapping):
    for col, w in mapping.items():
        ws.column_dimensions[col].width = w


# =====================================================================
# 8. Parametri fiscali
# =====================================================================
par = wb.active
par.title = "Parametri fiscali"
title(par, "Parametri fiscali și comerciali",
      "Date de intrare (albastru) • se modifică aici, nu în formule • toate foile se recalculează automat")

put(par, "A3", "Parametru general", HDR, fill=HDR_FILL, align=CENTER)
put(par, "B3", "Valoare", HDR, fill=HDR_FILL, align=CENTER)
put(par, "C3", "Sursă / observație", HDR, fill=HDR_FILL, align=CENTER)
general = [
    ("Cota TVA standard la vânzare (RM)", 0.20, PCT, "Codul fiscal RM; 0% pentru exportul de servicii (scutit cu drept de deducere)."),
    ("Prag minim de plată implicit (MDL)", 1000, MONEY, "Contract-cadru, art. 6.34. Se poate schimba per titular mai jos."),
    ("Bonus promoțional inclus în baza fiscală TVA (DA / NU)", "NU", None,
     "DE VALIDAT (spec. §17.A). NU = TVA se calculează doar pe partea plătită cu bani (cum face sistemul azi)."),
    ("Perioada raportată — de la", date(2026, 11, 1), "dd.mm.yyyy", "Raport lunar (art. 6.27)."),
    ("Perioada raportată — până la", date(2026, 11, 30), "dd.mm.yyyy", ""),
    ("Moneda raportului", "MDL", None, ""),
]
for i, (label, value, fmt, note) in enumerate(general):
    r = 4 + i
    put(par, f"A{r}", label, BOLD)
    put(par, f"B{r}", value, BLUE, fmt)
    put(par, f"C{r}", note, NOTE, align=WRAP)
P_VAT, P_MIN, P_BONUS, P_FROM, P_TO, P_CUR = (f"{PAR}!$B${r}" for r in range(4, 10))

# ---- holders ----
H0 = 13  # header row
par[f"A{H0 - 1}"] = "Titulari — date fiscale (spec. §4)"
par[f"A{H0 - 1}"].font = Font(name=F, bold=True, size=12, color=NAVY)
holder_cols = ["Titular ID", "Denumire titular", "Tip persoană\n(PF / PJ)", "Rezidență fiscală\n(RM / altă țară)",
               "Statut TVA\n(Plătitor / Neplătitor / Neaplicabil)", "Cota TVA factură titular",
               "TVA deductibilă pentru agregator\n(DA / NU)", "Cota impozit reținut la sursă", "IDNO / IDNP", "IBAN",
               "Prag minim de plată (MDL)", "Data aplicării statutului fiscal", "Sold reportat din perioadele precedente (MDL)",
               "Plăți efectuate în perioadă (MDL)", "Contract încetat\n(DA / NU)"]
header_row(par, H0, holder_cols, height=58)
holders = [
    ("T0001", "Studio Demo SRL", "PJ", "RM", "Plătitor", 0.20, "DA", 0, "1012600000001", "MD00DEMO0000000000000001", 1000, date(2026, 1, 1), 920, 0, "NU"),
    ("T0002", "Nord Film SRL", "PJ", "RM", "Neplătitor", 0, "NU", 0, "1012600000002", "MD00DEMO0000000000000002", 1000, date(2026, 1, 1), 0, 0, "NU"),
    ("T0003", "Ion Regizorul", "PF", "RM", "Neaplicabil", 0, "NU", 0.12, "2002000000003", "MD00DEMO0000000000000003", 1000, date(2026, 3, 1), 300, 0, "NU"),
    ("T0004", "Studio Nou SRL", "PJ", "RM", None, None, None, 0, "1012600000004", "MD00DEMO0000000000000004", 1000, date(2026, 11, 1), 0, 0, "NU"),
]
HROWS = 10  # room for holders
for i in range(HROWS):
    r = H0 + 1 + i
    data = holders[i] if i < len(holders) else (None,) * 15
    for j, v in enumerate(data):
        fmt = {5: PCT, 7: PCT, 10: MONEY, 11: "dd.mm.yyyy", 12: MONEY, 13: MONEY}.get(j)
        put(par, par.cell(row=r, column=j + 1).coordinate, v, BLUE, fmt)
H_FIRST, H_LAST = H0 + 1, H0 + HROWS
par.cell(row=H0 + 4, column=17, value="← T0004: statut TVA necompletat → calcul NEVALIDAT (TEST 6)").font = RED


def hcol(letter):
    return f"{PAR}!${letter}${H_FIRST}:${letter}${H_LAST}"


H_ID = hcol("A")

# ---- contracts ----
C0 = H_LAST + 4
par[f"A{C0 - 1}"] = "Filme și contracte (spec. §5) — cota agregatorului = 100% − cota titularului"
par[f"A{C0 - 1}"].font = Font(name=F, bold=True, size=12, color=NAVY)
header_row(par, C0, ["Film ID", "Titlul filmului", "Titular ID", "Contract ID", "Cota titularului", "Cota agregatorului",
                     "În vigoare de la", "Expiră la", "Modele de exploatare autorizate"], height=40)
films = [
    ("F001", "Carbon", "T0001", "C-2026-001", 0.50, date(2026, 1, 1), None, "TVOD (închiriere), EST (cumpărare)"),
    ("F002", "Teambuilding", "T0001", "C-2026-002", 0.40, date(2026, 1, 1), None, "TVOD, EST"),
    ("F003", "Ultima vară", "T0002", "C-2026-003", 0.50, date(2026, 1, 1), None, "TVOD"),
    ("F004", "Drumul spre casă", "T0003", "C-2026-004", 0.50, date(2026, 3, 1), None, "TVOD, EST"),
    ("F005", "Film nou", "T0004", "C-2026-005", 0.50, date(2026, 11, 1), None, "TVOD"),
]
FROWS = 15
for i in range(FROWS):
    r = C0 + 1 + i
    d = films[i] if i < len(films) else (None,) * 8
    put(par, f"A{r}", d[0], BLUE)
    put(par, f"B{r}", d[1], BLUE)
    put(par, f"C{r}", d[2], BLUE)
    put(par, f"D{r}", d[3], BLUE)
    put(par, f"E{r}", d[4], BLUE, PCT)
    put(par, f"F{r}", f'=IF(E{r}="","",1-E{r})', BLACK, PCT)
    put(par, f"G{r}", d[5], BLUE, "dd.mm.yyyy")
    put(par, f"H{r}", d[6], BLUE, "dd.mm.yyyy")
    put(par, f"I{r}", d[7], BLUE)
F_FIRST, F_LAST = C0 + 1, C0 + FROWS


def fcol(letter):
    return f"{PAR}!${letter}${F_FIRST}:${letter}${F_LAST}"


r = F_LAST + 2
for line in [
    "Statutul fiscal nu se deduce din denumire sau din tipul persoanei: se completează explicit. Câmp gol → calcul NEVALIDAT.",
    "Titularii nerezidenți (rezidență ≠ RM) nu primesc formulele rezidenților: calculul e marcat NEVALIDAT până la validarea regimului (§17.E).",
    "În sistem, statutul fiscal și cota se păstrează cu istoric (data aplicării); fiecare tranzacție păstrează copia celor valabile la data ei.",
]:
    par[f"A{r}"] = line
    par[f"A{r}"].font = NOTE
    r += 1
widths(par, {"A": 44, "B": 22, "C": 16, "D": 16, "E": 22, "F": 14, "G": 20, "H": 14, "I": 34, "J": 28,
             "K": 14, "L": 14, "M": 18, "N": 14, "O": 12, "Q": 50})
par.column_dimensions["B"].width = 22
par.freeze_panes = "A4"

dv_type = DataValidation(type="list", formula1='"PF,PJ"', allow_blank=True)
dv_vat = DataValidation(type="list", formula1='"Plătitor,Neplătitor,Neaplicabil"', allow_blank=True)
dv_yn = DataValidation(type="list", formula1='"DA,NU"', allow_blank=True)
for dv in (dv_type, dv_vat, dv_yn):
    par.add_data_validation(dv)
dv_type.add(f"C{H_FIRST}:C{H_LAST}")
dv_vat.add(f"E{H_FIRST}:E{H_LAST}")
dv_yn.add(f"G{H_FIRST}:G{H_LAST}")
dv_yn.add(f"O{H_FIRST}:O{H_LAST}")
dv_yn.add("B6")

# =====================================================================
# 9. Calcul tranzacții (spec §12 — columns A..AB exactly as specified)
# =====================================================================
calc = wb.create_sheet("Calcul tranzacții")
cols = [
    ("A", "Transaction ID"), ("B", "Film ID"), ("C", "Titular ID"), ("D", "Tip titular"), ("E", "Rezidență fiscală"),
    ("F", "Plătitor TVA"), ("G", "TVA deductibilă permisă"), ("H", "Regim vânzare"), ("I", "Preț tranzacție (P)"),
    ("J", "Bonus promoțional (B)"), ("K", "Rambursare monetară (R)"), ("L", "Valoare monetară netă (V)"),
    ("M", "Deduceri comerciale admise (D)"), ("N", "Bază brută fiscală TVA (BF)"), ("O", "Cota TVA vânzare"),
    ("P", "TVA colectată (TVAc)"), ("Q", "Cota titularului (CT)"), ("R", "TVA exclusă din BR"),
    ("S", "Baza de repartizare (BR)"), ("T", "Remunerația titularului (RT)"), ("U", "Cota TVA factură titular"),
    ("V", "TVA factura titularului (TVAt)"), ("W", "TVA deductibilă (TVAd)"), ("X", "Cota impozit reținut"),
    ("Y", "Impozit reținut (IR)"), ("Z", "Suma netă titular (ST)"), ("AA", "Partea contractuală agregator (RA)"),
    ("AB", "Rezultat agregator înainte de cheltuieli"),
    # extra columns (after AB, so the specified letters stay as in §12)
    ("AC", "Validare calcul"), ("AD", "Data și ora tranzacției"), ("AE", "Titlul filmului"), ("AF", "Contract ID"),
    ("AG", "Canal de plată"), ("AH", "Statut decontare"), ("AI", "Statut tranzacție"), ("AJ", "Spectator (pseudonim)"),
    ("AK", "Comision efectiv magazin aplicații"), ("AL", "Cost efectiv conversie valutară"), ("AM", "Alte deduceri admise"),
    ("AN", "Restituit în credit promoțional (informativ)"),
]
header_row(calc, 1, [c[1] for c in cols], height=58)
calc.freeze_panes = "D2"

tx = [
    # id, film, regime, datetime, price, bonus, refund, channel, settlement, status, viewer, store_comm, fx, other, promo_back
    ("TX-0001", "F001", "RM", datetime(2026, 11, 2, 20, 15), 120, 0, 0, "Card bancar", "Decontat", "Finalizată", "S001", 0, 0, 0, 0),
    ("TX-0002", "F001", "RM", datetime(2026, 11, 3, 21, 5), 49, 20, 0, "Apple Pay", "Decontat", "Finalizată", "S002", 0, 0, 0, 0),
    ("TX-0003", "F001", "RM", datetime(2026, 11, 5, 19, 40), 99, 0, 0, "App Store", "În curs de decontare", "Finalizată", "S003", 14.85, 1.19, 0, 0),
    ("TX-0004", "F001", "EXPORT", datetime(2026, 11, 6, 22, 10), 119, 0, 0, "Card bancar", "Decontat", "Finalizată", "S004", 0, 0, 0, 0),
    ("TX-0005", "F001", "RM", datetime(2026, 11, 13, 18, 0), 49, 49, 0, "Bonus de bun venit", "Decontat", "Finalizată", "S005", 0, 0, 0, 0),
    ("TX-0006", "F002", "RM", datetime(2026, 11, 10, 20, 30), 129, 0, 0, "MIA (plată instant)", "Decontat", "Finalizată", "S006", 0, 0, 0, 0),
    ("TX-0007", "F002", "RM", datetime(2026, 11, 15, 21, 45), 49, 0, 49, "Card bancar", "Decontat", "Returnată", "S007", 0, 0, 0, 0),
    ("TX-0008", "F002", "EXPORT", datetime(2026, 11, 17, 23, 0), 79, 0, 0, "Google Pay", "Decontat", "Finalizată", "S008", 0, 0, 0, 0),
    ("TX-0009", "F002", "RM", datetime(2026, 11, 12, 19, 15), 39, 10, 0, "Card bancar", "Decontat", "Finalizată", "S002", 0, 0, 0, 0),
    ("TX-0010", "F003", "RM", datetime(2026, 11, 4, 20, 0), 120, 0, 0, "Card bancar", "Decontat", "Finalizată", "S009", 0, 0, 0, 0),
    ("TX-0011", "F003", "EXPORT", datetime(2026, 11, 8, 17, 30), 120, 0, 0, "Card bancar", "Decontat", "Finalizată", "S010", 0, 0, 0, 0),
    ("TX-0012", "F003", "RM", datetime(2026, 11, 19, 21, 20), 49, 0, 0, "Apple Pay", "Decontat", "Finalizată", "S001", 0, 0, 0, 0),
    ("TX-0013", "F004", "RM", datetime(2026, 11, 7, 20, 45), 120, 0, 0, "Card bancar", "Decontat", "Finalizată", "S011", 0, 0, 0, 0),
    ("TX-0014", "F004", "EXPORT", datetime(2026, 11, 9, 22, 30), 120, 0, 0, "Card bancar", "Decontat", "Finalizată", "S012", 0, 0, 0, 0),
    ("TX-0015", "F004", "RM", datetime(2026, 11, 21, 19, 0), 99, 0, 0, "App Store", "În curs de decontare", "Finalizată", "S003", 29.70, 2.08, 0, 0),
    ("TX-0016", "F005", "RM", datetime(2026, 11, 20, 20, 0), 99, 0, 0, "Card bancar", "Decontat", "Finalizată", "S009", 0, 0, 0, 0),
]
CROWS = 200  # formula rows prepared for data entry
C_LAST = 1 + CROWS


def lk_text(col_letter, r):
    m = f"MATCH($C{r},{H_ID},0)"
    return f'=IF($C{r}="","",IF(INDEX({hcol(col_letter)},{m})="","",INDEX({hcol(col_letter)},{m})))'


money_cols = {"I", "J", "K", "L", "M", "N", "P", "R", "S", "T", "V", "W", "Y", "Z", "AA", "AB", "AK", "AL", "AM", "AN"}
pct_cols = {"O", "Q", "U", "X"}
for i in range(CROWS):
    r = 2 + i
    d = tx[i] if i < len(tx) else None
    film_m = f"MATCH($B{r},{fcol('A')},0)"
    hol_m = f"MATCH($C{r},{H_ID},0)"
    formulas = {
        "C": f'=IF($B{r}="","",INDEX({fcol("C")},{film_m}))',
        "D": lk_text("C", r),
        "E": lk_text("D", r),
        "F": f'=IF($C{r}="","",IF(INDEX({hcol("E")},{hol_m})="","",IF(INDEX({hcol("E")},{hol_m})="Plătitor","DA","NU")))',
        "G": lk_text("G", r),
        "L": f"=I{r}-J{r}-K{r}",
        "M": f"=AK{r}+AL{r}+AM{r}",
        "N": f'=I{r}-K{r}-IF({P_BONUS}="DA",0,J{r})',
        "O": f'=IF(H{r}="RM",{P_VAT},IF(H{r}="EXPORT",0,""))',
        "P": f"=ROUND(N{r}*O{r}/(1+O{r}),2)",
        "Q": f'=IF($B{r}="","",INDEX({fcol("E")},{film_m}))',
        "R": f'=IF(AND(D{r}="PJ",F{r}="DA",G{r}="DA"),0,P{r})',
        "S": f"=L{r}-M{r}-R{r}",
        "T": f"=ROUND(S{r}*Q{r},2)",
        "U": f'=IF($C{r}="","",N(INDEX({hcol("F")},{hol_m})))',
        "V": f"=ROUND(T{r}*U{r}/(1+U{r}),2)",
        "W": f'=IF(G{r}="DA",V{r},0)',
        "X": f'=IF($C{r}="","",N(INDEX({hcol("H")},{hol_m})))',
        "Y": f"=ROUND(T{r}*X{r},2)",
        "Z": f"=T{r}-Y{r}",
        "AA": f"=S{r}-T{r}",
        "AB": f"=L{r}-M{r}-T{r}-P{r}+W{r}",
        "AC": (f'=IF($A{r}="","",IF(OR(C{r}="",D{r}="",E{r}="",F{r}="",G{r}="",Q{r}=""),"NEVALIDAT: date fiscale lipsă",'
               f'IF(E{r}<>"RM","NEVALIDAT: titular nerezident",'
               f'IF(AND(F{r}="DA",INDEX({hcol("F")},{hol_m})=""),"NEVALIDAT: cota TVA factură lipsă",'
               f'IF(AND(D{r}="PF",F{r}="DA"),"NEVALIDAT: regim neacoperit (PF plătitor TVA)",'
               f'IF(AND(G{r}="DA",F{r}<>"DA"),"NEVALIDAT: TVA deductibilă fără statut de plătitor",'
               f'IF(AND(H{r}<>"RM",H{r}<>"EXPORT"),"NEVALIDAT: regim vânzare lipsă",'
               f'IF(L{r}<0,"NEVALIDAT: bonus + rambursare > preț","OK"))))))))'),
        "AE": f'=IF($B{r}="","",INDEX({fcol("B")},{film_m}))',
        "AF": f'=IF($B{r}="","",INDEX({fcol("D")},{film_m}))',
    }
    if d is None:
        # empty data row: keep formulas only where they stay blank-safe
        for col in ("C", "D", "E", "F", "G", "Q", "U", "X", "AC", "AE", "AF"):
            put(calc, f"{col}{r}", formulas[col], BLACK, "0%" if col in pct_cols else None)
        continue
    inputs = {"A": d[0], "B": d[1], "H": d[2], "AD": d[3], "I": d[4], "J": d[5], "K": d[6], "AG": d[7], "AH": d[8],
              "AI": d[9], "AJ": d[10], "AK": d[11], "AL": d[12], "AM": d[13], "AN": d[14]}
    for col, _ in cols:
        ref = f"{col}{r}"
        fmt = MONEY if col in money_cols else PCT if col in pct_cols else None
        if col == "AD":
            fmt = "dd.mm.yyyy hh:mm"
        if col in inputs:
            put(calc, ref, inputs[col], BLUE, fmt)
        else:
            font = GREEN if col == "Z" else RED if col in ("J", "K", "M", "R") else BLACK
            put(calc, ref, formulas[col], font, fmt)

calc.conditional_formatting.add(f"A2:AN{C_LAST}", FormulaRule(formula=['LEFT($AC2,9)="NEVALIDAT"'],
                                                             fill=PatternFill("solid", fgColor="FDE2E2")))
calc.conditional_formatting.add(f"AC2:AC{C_LAST}", FormulaRule(formula=['$AC2="OK"'], font=Font(color="008000", bold=True)))
dv_reg = DataValidation(type="list", formula1='"RM,EXPORT"', allow_blank=True)
calc.add_data_validation(dv_reg)
dv_reg.add(f"H2:H{C_LAST}")
dv_set = DataValidation(type="list", formula1='"Decontat,În curs de decontare"', allow_blank=True)
calc.add_data_validation(dv_set)
dv_set.add(f"AH2:AH{C_LAST}")
for col, _ in cols:
    calc.column_dimensions[col].width = 13
widths(calc, {"A": 11, "B": 8, "C": 9, "AC": 34, "AD": 16, "AE": 18, "AG": 20, "AH": 20})


def ccol(letter):
    return f"{CALC}!${letter}$2:${letter}${C_LAST}"


OK = f'{ccol("AC")},"OK"'

# =====================================================================
# 3. Titulari (all holders — aggregation and settlement status)
# =====================================================================
tit = wb.create_sheet("Titulari")
title(tit, "Titulari — centralizare și situația decontărilor",
      "Toate valorile = formule SUMIFS din „Calcul tranzacții” (doar tranzacțiile validate) • decontări conform art. 6.29 și 6.34")
tcols = ["Titular ID", "Denumire", "Tip", "Rezidență", "Statut TVA", "Filme", "Achiziții", "Valoarea achizițiilor",
         "Baza de repartizare", "Remunerația titularului (RT)", "din care TVA factură (TVAt)", "TVA deductibilă (TVAd)",
         "Impozit reținut (IR)", "Suma netă cuvenită (ST)", "Partea agregatorului (RA)", "Rezultat agregator",
         "Tranzacții nevalidate", "Sold reportat precedent", "Plăți efectuate", "Total acumulat", "din care în curs de decontare",
         "Exigibil (decontat)", "Prag minim", "Contract încetat", "DISPONIBIL PENTRU PLATĂ", "Sold reportat final"]
header_row(tit, 4, tcols, height=58)
T_FIRST = 5
for i in range(HROWS):
    r = T_FIRST + i
    pr = H_FIRST + i
    pid = f"{PAR}!$A${pr}"
    by = f'{ccol("C")},$A{r}'

    def s(col):
        return f'=IF($A{r}="","",SUMIFS({ccol(col)},{by},{OK}))'

    row = {
        "A": f'=IF({pid}="","",{pid})',
        "B": f'=IF($A{r}="","",{PAR}!$B${pr})',
        "C": f'=IF($A{r}="","",{PAR}!$C${pr})',
        "D": f'=IF($A{r}="","",{PAR}!$D${pr})',
        "E": f'=IF($A{r}="","",IF({PAR}!$E${pr}="","NECOMPLETAT",{PAR}!$E${pr}))',
        "F": f'=IF($A{r}="","",COUNTIFS({fcol("C")},$A{r}))',
        "G": f'=IF($A{r}="","",COUNTIFS({by}))',
        "H": f'=IF($A{r}="","",SUMIFS({ccol("I")},{by}))',
        "I": s("S"), "J": s("T"), "K": s("V"), "L": s("W"), "M": s("Y"), "N": s("Z"), "O": s("AA"), "P": s("AB"),
        "Q": f'=IF($A{r}="","",COUNTIFS({by},{ccol("AC")},"NEVALIDAT*"))',
        "R": f'=IF($A{r}="","",N({PAR}!$M${pr}))',
        "S": f'=IF($A{r}="","",N({PAR}!$N${pr}))',
        "T": f'=IF($A{r}="","",R{r}+N{r}-S{r})',
        "U": f'=IF($A{r}="","",SUMIFS({ccol("Z")},{by},{OK},{ccol("AH")},"În curs de decontare"))',
        "V": f'=IF($A{r}="","",T{r}-U{r})',
        "W": f'=IF($A{r}="","",IF({PAR}!$K${pr}="",{P_MIN},{PAR}!$K${pr}))',
        "X": f'=IF($A{r}="","",IF({PAR}!$O${pr}="","NU",{PAR}!$O${pr}))',
        "Y": f'=IF($A{r}="","",IF(Q{r}>0,0,IF(OR(X{r}="DA",V{r}>=W{r}),MAX(0,V{r}),0)))',
        "Z": f'=IF($A{r}="","",T{r}-Y{r})',
    }
    for j, col in enumerate("ABCDEFGHIJKLMNOPQRSTUVWXYZ"):
        fmt = MONEY if col in "HIJKLMNOPRSTUVWYZ" else None
        font = GREEN if col in ("N", "Y") else RED if col in ("M", "Q") else BLACK
        put(tit, f"{col}{r}", row[col], font, fmt)
T_LAST = T_FIRST + HROWS - 1
tr = T_LAST + 1
put(tit, f"A{tr}", "TOTAL", BOLD, fill=TOT_FILL)
for col in "BCDEF":
    put(tit, f"{col}{tr}", None, fill=TOT_FILL)
for col in "GHIJKLMNOPQRSTUVYZ":
    put(tit, f"{col}{tr}", f"=SUM({col}{T_FIRST}:{col}{T_LAST})", BOLD, None if col in "GQ" else MONEY, fill=TOT_FILL)
for col in "WX":
    put(tit, f"{col}{tr}", None, fill=TOT_FILL)
tit[f"A{tr + 2}"] = ("Disponibil pentru plată = exigibil, dacă exigibilul ≥ pragul minim (sau contractul a încetat); altfel 0 și suma "
                     "se reportează. Exigibil = sold precedent + suma netă curentă − plăți efectuate − sume în curs de decontare "
                     "(App Store/alți intermediari încă neîncasați). Un titular cu tranzacții nevalidate nu primește plată până la validare.")
tit[f"A{tr + 2}"].font = NOTE
widths(tit, {"A": 10, "B": 20, "C": 6, "D": 10, "E": 14})
for col in "FGHIJKLMNOPQRSTUVWXYZ":
    tit.column_dimensions[col].width = 13
tit.freeze_panes = "C5"

# =====================================================================
# 1. Rezumat (holder-facing, for the selected Titular ID)
# =====================================================================
rez = wb.create_sheet("Rezumat", 0)
title(rez, "Raportul filmelor tale", "Filmoteca.md • raport lunar al titularului (art. 6.27) • valorile sunt formule din „Calcul tranzacții”")
put(rez, "A4", "Titular ID (alegeți din listă)", BOLD, fill=SEC_FILL)
put(rez, "B4", "T0001", Font(name=F, color="0000FF", bold=True, size=12), fill=PatternFill("solid", fgColor="FFF7D6"))
put(rez, "C4", "← schimbați în T0002 / T0003 / T0004: tot raportul se recalculează", NOTE, border=False)
dv_sel = DataValidation(type="list", formula1=f"={PAR}!$A${H_FIRST}:$A${H_FIRST + len(holders) - 1}", allow_blank=False)
rez.add_data_validation(dv_sel)
dv_sel.add("B4")
SEL = "Rezumat!$B$4"
hm = f"MATCH($B$4,{H_ID},0)"
tm = f"MATCH($B$4,Titulari!$A${T_FIRST}:$A${T_LAST},0)"


def tval(col):
    return f"INDEX(Titulari!${col}${T_FIRST}:${col}${T_LAST},{tm})"


rows = [
    ("Datele titularului", None, None, "section"),
    ("Denumirea titularului", f"=INDEX({hcol('B')},{hm})", None, "text"),
    ("Titular ID", "=$B$4", None, "text"),
    ("Tip persoană", f'=IF(INDEX({hcol("C")},{hm})="PJ","Persoană juridică (PJ)",IF(INDEX({hcol("C")},{hm})="PF","Persoană fizică (PF)","NECOMPLETAT"))', None, "text"),
    ("Rezidență fiscală", f'=IF(INDEX({hcol("D")},{hm})="RM","Republica Moldova",IF(INDEX({hcol("D")},{hm})="","NECOMPLETAT",INDEX({hcol("D")},{hm})&" (nerezident)"))', None, "text"),
    ("Statut TVA", f'=IF(INDEX({hcol("E")},{hm})="","NECOMPLETAT — calcul nevalidat",IF(INDEX({hcol("E")},{hm})="Plătitor","Plătitor TVA"&IF(INDEX({hcol("G")},{hm})="DA"," (TVA deductibilă pentru agregator)"," (TVA nedeductibilă pentru agregator)"),IF(INDEX({hcol("E")},{hm})="Neplătitor","Neplătitor TVA","Neaplicabil (persoană fizică)")))', None, "text"),
    ("Perioada raportată", f'=TEXT({P_FROM},"dd.mm.yyyy")&" – "&TEXT({P_TO},"dd.mm.yyyy")', None, "text"),
    ("Moneda raportului", f"={P_CUR}", None, "text"),
    ("Starea calculului", f'=IF({tval("Q")}>0,"NEVALIDAT: "&IF({tval("Q")}=1,"1 tranzacție așteaptă",{tval("Q")}&" tranzacții așteaptă")&" date fiscale","Validat — toate tranzacțiile au date fiscale complete")', None, "status"),
    (None, None, None, "blank"),
    ("Indicatori principali", None, None, "section"),
    ("Valoarea totală a achizițiilor", f"=SUMIFS({ccol('I')},{ccol('C')},$B$4)", "Prețul tuturor cumpărărilor filmelor tale, inclusiv partea plătită cu bonus. Nu este egală cu banii încasați.", "money"),
    ("Numărul achizițiilor", f"=COUNTIFS({ccol('C')},$B$4)", "De câte ori au fost cumpărate sau închiriate filmele tale.", "int"),
    ("Numărul spectatorilor", f"=SUMPRODUCT(({ccol('C')}=$B$4)/(COUNTIFS({ccol('C')},{ccol('C')},{ccol('AJ')},{ccol('AJ')})+({ccol('C')}<>$B$4)))", "Persoane diferite (fără date personale).", "int"),
    ("Numărul filmelor vândute", f"=SUMPRODUCT(({fcol('A')}<>\"\")*(COUNTIFS({ccol('B')},{fcol('A')},{ccol('C')},$B$4)>0))", None, "int"),
    ("Remunerația calculată a titularului", f"=B42", "Partea ta din baza de repartizare, inclusiv TVA din factura ta, dacă ești plătitor TVA.", "money"),
    ("Suma netă cuvenită titularului", f"=B45", "Remunerația minus impozitul reținut la sursă.", "key"),
    ("Suma disponibilă pentru plată", f"=B54", "Suma care se poate vira acum, după prag și decontări.", "key"),
    ("Sold reportat", f"=B55", "Rămâne în contul tău și se adaugă la luna următoare.", "money"),
    (None, None, None, "blank"),
    ("De la vânzări la remunerația ta", None, None, "section"),
]
r = 6
for label, formula, note, kind in rows:
    if kind == "blank":
        r += 1
        continue
    if kind == "section":
        put(rez, f"A{r}", label, HDR, fill=HDR_FILL)
        put(rez, f"B{r}", "MDL" if label != "Datele titularului" else "", HDR, fill=HDR_FILL, align=CENTER)
        put(rez, f"C{r}", "Ce înseamnă" if label != "Datele titularului" else "", HDR, fill=HDR_FILL)
        r += 1
        continue
    put(rez, f"A{r}", label, BOLD if kind in ("key", "status") else BLACK)
    fmt = MONEY if kind in ("money", "key") else "0" if kind == "int" else None
    font = GREEN if kind == "key" else BLACK
    put(rez, f"B{r}", formula, font, fmt, fill=KEY_FILL if kind == "key" else None)
    put(rez, f"C{r}", note, NOTE, align=WRAP)
    if kind in ("text", "status"):
        rez.merge_cells(f"B{r}:C{r}")
    r += 1
# r is now the first waterfall row; fix the absolute references used above
WF = r
KPI_TOTAL_ROW = next(rr for rr in range(6, WF) if rez[f'A{rr}'].value == 'Valoarea totală a achizițiilor')


def sel_sum(col, extra=""):
    return f"SUMIFS({ccol(col)},{ccol('C')},$B$4,{OK}{extra})"


wf = [
    ("   Vânzări în Republica Moldova", '=' + sel_sum("I", "," + ccol("H") + ',"RM"'), "informativ: valoarea achizițiilor livrate în RM", "info"),
    ("   Vânzări clasificate fiscal ca export", '=' + sel_sum("I", "," + ccol("H") + ',"EXPORT"'), "informativ: livrare în afara RM — TVA 0%", "info"),
    ("1. Valoarea totală a achizițiilor (P)", f'={sel_sum("I")}', "prețul tuturor cumpărărilor validate", "start"),
    ("2. Bonusuri promoționale utilizate (B)", f'=-{sel_sum("J")}', "credit gratuit oferit de Filmoteca.md — nu sunt bani încasați", "minus"),
    ("3. Rambursări monetare (R)", f'=-{sel_sum("K")}', "bani întorși spectatorilor pentru cumpărări anulate", "minus"),
    ("4. Valoarea monetară netă (V = P − B − R)", f'={sel_sum("L")}', "banii încasați efectiv pentru filmele tale", "sub"),
    ("5. Deduceri comerciale admise (D)", f'=-{sel_sum("M")}', "comisionul efectiv App Store / Google Play + cost de conversie; comisioanele bancare NU se scad", "minus"),
    ("6. TVA colectată din vânzări (informativ)", f'={sel_sum("P")}', "TVA datorată statului din vânzările în RM; la export 0", "info"),
    ("7. TVA exclusă din baza de repartizare", f'=-{sel_sum("R")}', "0 pentru PJ plătitor TVA cu TVA deductibilă; altfel egală cu TVA colectată", "minus"),
    ("8. BAZA DE REPARTIZARE (BR = V − D − TVA exclusă)", f'={sel_sum("S")}', "suma care se împarte între tine și platformă", "sub"),
    ("9. Cota contractuală a titularului", f'=IF(COUNTIFS({ccol("C")},$B$4,{OK})=0,"",IF(_xlfn.MINIFS({ccol("Q")},{ccol("C")},$B$4,{OK})=_xlfn.MAXIFS({ccol("Q")},{ccol("C")},$B$4,{OK}),TEXT(_xlfn.MINIFS({ccol("Q")},{ccol("C")},$B$4,{OK}),"0%"),"diferă pe filme"))', "din contractul fiecărui film", "text"),
    ("10. REMUNERAȚIA TOTALĂ A TITULARULUI (RT = BR × CT)", f'={sel_sum("T")}', "partea ta", "sub"),
    ("11.    din care TVA aferentă facturii tale (TVAt)", f'={sel_sum("V")}', "inclusă în remunerație, nu se adaugă peste ea; 0 dacă nu ești plătitor TVA", "info"),
    ("12. Impozit reținut la sursă (IR)", f'=-{sel_sum("Y")}', "12% pentru persoane fizice; se virează la buget în numele tău", "minus"),
    ("13. SUMA NETĂ CUVENITĂ TITULARULUI (ST = RT − IR)", f'={sel_sum("Z")}', "", "key"),
]
for i, (label, formula, note, kind) in enumerate(wf):
    rr = WF + i
    put(rez, f"A{rr}", label, BOLD if kind in ("sub", "key") else BLACK)
    fmt = None if kind == "text" else MONEY
    font = GREEN if kind == "key" else RED if kind == "minus" else BLACK
    put(rez, f"B{rr}", formula, font, fmt, fill=KEY_FILL if kind == "key" else TOT_FILL if kind == "sub" else None,
        align=Alignment(horizontal="right") if kind == "text" else None)
    put(rez, f"C{rr}", note, NOTE, align=WRAP)
W_RM, W_EX, W_P, W_B, W_R, W_V, W_D, W_TVAC, W_EXCL, W_BR, W_CT, W_RT, W_TVAT, W_IR, W_ST = range(WF, WF + 15)
RT_ROW, ST_ROW = W_RT, W_ST
assert rez[f"A{RT_ROW}"].value.startswith("10.") and rez[f"A{ST_ROW}"].value.startswith("13.")

r = WF + len(wf) + 1
put(rez, f"A{r}", "Verificări de reconciliere", HDR, fill=HDR_FILL)
put(rez, f"B{r}", "Rezultat", HDR, fill=HDR_FILL, align=CENTER)
put(rez, f"C{r}", "Regula verificată", HDR, fill=HDR_FILL)
checks = [
    ("RM + export = total achiziții", f"=IF(ROUND(B{W_RM}+B{W_EX}-B{W_P},2)=0,\"OK\",\"EROARE\")", "pasul 1"),
    ("V = P − B − R", f"=IF(ROUND(B{W_P}+B{W_B}+B{W_R}-B{W_V},2)=0,\"OK\",\"EROARE\")", "pasul 4"),
    ("BR = V − D − TVA exclusă", f"=IF(ROUND(B{W_V}+B{W_D}+B{W_EXCL}-B{W_BR},2)=0,\"OK\",\"EROARE\")", "pasul 8"),
    ("ST = RT − IR", f"=IF(ROUND(B{W_RT}+B{W_IR}-B{W_ST},2)=0,\"OK\",\"EROARE\")", "pasul 13"),
    ("ST = totalul din „Pe filme” pentru titular", f"=IF(ROUND(B{W_ST}-SUMIFS('Pe filme'!$P$5:$P$19,'Pe filme'!$C$5:$C$19,$B$4),2)=0,\"OK\",\"EROARE\")", "film ↔ tranzacții"),
    ("ST = rândul titularului din „Titulari”", f"=IF(ROUND(B{W_ST}-{tval('N')},2)=0,\"OK\",\"EROARE\")", "titular ↔ tranzacții"),
]
for i, (label, formula, note) in enumerate(checks):
    rr = r + 1 + i
    put(rez, f"A{rr}", label)
    put(rez, f"B{rr}", formula, BOLD, align=Alignment(horizontal="center"))
    put(rez, f"C{rr}", note, NOTE)
rez.conditional_formatting.add(f"B{r + 1}:B{r + len(checks)}", FormulaRule(formula=[f'B{r + 1}="OK"'], font=Font(color="008000", bold=True)))
rez.conditional_formatting.add(f"B{r + 1}:B{r + len(checks)}", FormulaRule(formula=[f'B{r + 1}<>"OK"'], font=Font(color="C00000", bold=True)))
CHECK_FIRST, CHECK_LAST = r + 1, r + len(checks)

r = CHECK_LAST + 2
SET0 = r
put(rez, f"A{r}", "Situația decontărilor", HDR, fill=HDR_FILL)
put(rez, f"B{r}", "MDL", HDR, fill=HDR_FILL, align=CENTER)
put(rez, f"C{r}", "Ce înseamnă", HDR, fill=HDR_FILL)
settle = [
    ("Sold reportat din perioadele precedente", f"={tval('R')}", "sume cuvenite neplătite încă (sub prag sau nedecontate)", "money"),
    ("Remunerația netă aferentă perioadei curente", f"=B{ST_ROW}", "pasul 13", "money"),
    ("Plăți efectuate în perioadă", f"=-{tval('S')}", "", "minus"),
    ("Total acumulat", f"={tval('T')}", "", "sub"),
    ("   din care în curs de decontare de la intermediari", f"=-{tval('U')}", "ex. App Store: Apple plătește cu întârziere; devine disponibil după încasare", "minus"),
    ("Prag minim de plată", f"={tval('W')}", "art. 6.34; sub prag, suma se reportează", "money"),
    ("DISPONIBIL PENTRU PLATĂ", f"={tval('Y')}", "se virează până la data de 20 a lunii următoare, după primirea documentelor fiscale", "key"),
    ("Sold reportat în perioada următoare", f"={tval('Z')}", "", "money"),
]
for i, (label, formula, note, kind) in enumerate(settle):
    rr = r + 1 + i
    put(rez, f"A{rr}", label, BOLD if kind in ("sub", "key") else BLACK)
    put(rez, f"B{rr}", formula, GREEN if kind == "key" else RED if kind == "minus" else BLACK, MONEY,
        fill=KEY_FILL if kind == "key" else TOT_FILL if kind == "sub" else None)
    put(rez, f"C{rr}", note, NOTE, align=WRAP)
AVAIL_ROW, CARRY_ROW = SET0 + 7, SET0 + 8
# point the KPI rows to the real rows
for rr in range(6, WF):
    v = rez[f"B{rr}"].value
    if v == "=B42":
        rez[f"B{rr}"].value = f"=B{RT_ROW}"
    elif v == "=B45":
        rez[f"B{rr}"].value = f"=B{ST_ROW}"
    elif v == "=B54":
        rez[f"B{rr}"].value = f"=B{AVAIL_ROW}"
    elif v == "=B55":
        rez[f"B{rr}"].value = f"=B{CARRY_ROW}"
r = CARRY_ROW + 2
for line in [
    "Comisioanele bancare (Visa, Mastercard, MIA, Apple Pay, Google Pay) și costurile tehnice sunt suportate de Filmoteca.md din partea sa — nu se scad din partea ta.",
    "Raportul se transmite lunar, până la data de 8 a lunii următoare; plata — până la data de 20, dacă suma disponibilă depășește pragul minim.",
]:
    rez[f"A{r}"] = line
    rez[f"A{r}"].font = NOTE
    r += 1
widths(rez, {"A": 58, "B": 22, "C": 80})

# =====================================================================
# 2. Pe filme
# =====================================================================
pf = wb.create_sheet("Pe filme", 1)
title(pf, "Vânzări pe filme", "Formule SUMIFS din „Calcul tranzacții” • sumele financiare includ doar tranzacțiile validate")
pcols = ["Film ID", "Titlul filmului", "Titular ID", "Cota contractuală", "Achiziții", "Valoarea achizițiilor",
         "Vânzări în RM", "Vânzări export", "Bonusuri și rambursări", "Deduceri comerciale admise", "Baza de repartizare",
         "Remunerația titularului", "TVA inclusă în remunerație", "Impozit reținut", "Partea agregatorului",
         "Suma netă cuvenită titularului", "Tranzacții nevalidate"]
header_row(pf, 4, pcols, height=48)
for i in range(FROWS):
    r = 5 + i
    fr = F_FIRST + i
    fid = f"{PAR}!$A${fr}"
    by = f"{ccol('B')},$A{r}"

    def s(col, extra=""):
        return f'=IF($A{r}="","",SUMIFS({ccol(col)},{by},{OK}{extra}))'

    row = {
        "A": f'=IF({fid}="","",{fid})',
        "B": f'=IF($A{r}="","",{PAR}!$B${fr})',
        "C": f'=IF($A{r}="","",{PAR}!$C${fr})',
        "D": f'=IF($A{r}="","",{PAR}!$E${fr})',
        "E": f'=IF($A{r}="","",COUNTIFS({by}))',
        "F": f'=IF($A{r}="","",SUMIFS({ccol("I")},{by}))',
        "G": f'=IF($A{r}="","",SUMIFS({ccol("I")},{by},{ccol("H")},"RM"))',
        "H": f'=IF($A{r}="","",SUMIFS({ccol("I")},{by},{ccol("H")},"EXPORT"))',
        "I": f'=IF($A{r}="","",SUMIFS({ccol("J")},{by},{OK})+SUMIFS({ccol("K")},{by},{OK}))',
        "J": s("M"), "K": s("S"), "L": s("T"), "M": s("V"), "N": s("Y"), "O": s("AA"), "P": s("Z"),
        "Q": f'=IF($A{r}="","",COUNTIFS({by},{ccol("AC")},"NEVALIDAT*"))',
    }
    for col in "ABCDEFGHIJKLMNOPQ":
        fmt = PCT if col == "D" else None if col in "ABCEQ" else MONEY
        font = GREEN if col == "P" else RED if col in "IJNQ" else BLACK
        put(pf, f"{col}{r}", row[col], font, fmt)
tr = 5 + FROWS
put(pf, f"A{tr}", "TOTAL", BOLD, fill=TOT_FILL)
for col in "BCD":
    put(pf, f"{col}{tr}", None, fill=TOT_FILL)
for col in "EFGHIJKLMNOPQ":
    put(pf, f"{col}{tr}", f"=SUM({col}5:{col}{tr - 1})", BOLD, None if col in "EQ" else MONEY, fill=TOT_FILL)
put(pf, f"A{tr + 1}", "Verificare: total = „Calcul tranzacții”", NOTE, border=False)
put(pf, f"F{tr + 1}", f'=IF(ROUND(F{tr}-SUM({ccol("I")}),2)=0,"OK","EROARE")', BOLD, border=False)
put(pf, f"K{tr + 1}", f'=IF(ROUND(K{tr}-SUMIFS({ccol("S")},{OK}),2)=0,"OK","EROARE")', BOLD, border=False)
put(pf, f"P{tr + 1}", f'=IF(ROUND(P{tr}-SUMIFS({ccol("Z")},{OK}),2)=0,"OK","EROARE")', BOLD, border=False)
pf[f"A{tr + 3}"] = "În raportul trimis unui titular apar doar filmele lui; aici DEMO arată toți titularii, ca să se vadă cele șase scenarii."
pf[f"A{tr + 3}"].font = NOTE
widths(pf, {"A": 9, "B": 20, "C": 10, "D": 11})
for col in "EFGHIJKLMNOPQ":
    pf.column_dimensions[col].width = 14
PF_TOTAL = tr

# =====================================================================
# 4. Pe zile (selected holder)
# =====================================================================
pz = wb.create_sheet("Pe zile", 3)
title(pz, "Vânzări pe zile", "Pentru titularul ales în „Rezumat” • COUNTIFS / SUMIFS după data tranzacției")
header_row(pz, 4, ["Data", "Ziua", "Achiziții", "Valoarea achizițiilor", "Suma netă cuvenită"])
start = date(2026, 11, 1)
for i in range(30):
    r = 5 + i
    put(pz, f"A{r}", f"={P_FROM}+{i}" if i else f"={P_FROM}", BLACK, "dd.mm.yyyy")
    put(pz, f"B{r}", f'=CHOOSE(WEEKDAY(A{r},2),"luni","marți","miercuri","joi","vineri","sâmbătă","duminică")')
    crit = f'{ccol("AD")},">="&A{r},{ccol("AD")},"<"&(A{r}+1),{ccol("C")},{SEL}'
    put(pz, f"C{r}", f"=COUNTIFS({crit})", BLACK, "0")
    put(pz, f"D{r}", f"=SUMIFS({ccol('I')},{crit})", BLACK, MONEY)
    put(pz, f"E{r}", f"=SUMIFS({ccol('Z')},{crit},{OK})", GREEN, MONEY)
tr = 35
put(pz, f"A{tr}", "TOTAL", BOLD, fill=TOT_FILL)
put(pz, f"B{tr}", None, fill=TOT_FILL)
for col in "CDE":
    put(pz, f"{col}{tr}", f"=SUM({col}5:{col}34)", BOLD, "0" if col == "C" else MONEY, fill=TOT_FILL)
put(pz, f"A{tr + 1}", "Verificare cu „Rezumat”", NOTE, border=False)
put(pz, f"D{tr + 1}", f'=IF(ROUND(D{tr}-Rezumat!$B${KPI_TOTAL_ROW},2)=0,"OK","EROARE")', BOLD, border=False)
put(pz, f"E{tr + 1}", f'=IF(ROUND(E{tr}-Rezumat!$B${ST_ROW},2)=0,"OK","EROARE")', BOLD, border=False)
widths(pz, {"A": 13, "B": 12, "C": 11, "D": 20, "E": 20})

# =====================================================================
# 5. Cum s-a vândut (selected holder)
# =====================================================================
cs = wb.create_sheet("Cum s-a vândut", 4)
title(cs, "Cum s-a vândut", "Pentru titularul ales în „Rezumat” • comisioanele bancare nu se scad din partea titularului")
blocks = [
    ("Unde a fost livrat serviciul", "H", [("RM", "Republica Moldova"), ("EXPORT", "Export (în afara RM)")]),
    ("Cum au plătit spectatorii", "AG", [(c, c) for c in ["Card bancar", "Apple Pay", "Google Pay", "MIA (plată instant)", "App Store", "Bonus de bun venit"]]),
    ("Statutul decontării", "AH", [("Decontat", "Decontat (bani încasați)"), ("În curs de decontare", "În curs de decontare")]),
]
r = 4
for name, col, items in blocks:
    header_row(cs, r, [name, "Achiziții", "Valoarea achizițiilor", "Bonus", "Deduceri admise (magazin + conversie)",
                       "Baza de repartizare", "Suma netă cuvenită"], height=36)
    first = r + 1
    for key, label in items:
        r += 1
        crit = f'{ccol(col)},"{key}",{ccol("C")},{SEL}'
        put(cs, f"A{r}", label)
        put(cs, f"B{r}", f"=COUNTIFS({crit})", BLACK, "0")
        put(cs, f"C{r}", f"=SUMIFS({ccol('I')},{crit})", BLACK, MONEY)
        put(cs, f"D{r}", f"=SUMIFS({ccol('J')},{crit},{OK})", RED, MONEY)
        put(cs, f"E{r}", f"=SUMIFS({ccol('M')},{crit},{OK})", RED, MONEY)
        put(cs, f"F{r}", f"=SUMIFS({ccol('S')},{crit},{OK})", BLACK, MONEY)
        put(cs, f"G{r}", f"=SUMIFS({ccol('Z')},{crit},{OK})", GREEN, MONEY)
    r += 1
    put(cs, f"A{r}", "TOTAL", BOLD, fill=TOT_FILL)
    for c2 in "BCDEFG":
        put(cs, f"{c2}{r}", f"=SUM({c2}{first}:{c2}{r - 1})", BOLD, "0" if c2 == "B" else MONEY, fill=TOT_FILL)
    put(cs, f"H{r}", f'=IF(ROUND(C{r}-Rezumat!$B${KPI_TOTAL_ROW},2)+ROUND(G{r}-Rezumat!$B${ST_ROW},2)=0,"OK","EROARE")', BOLD, border=False)
    r += 3
cs[f"A{r - 1}"] = ("Apple Pay ≠ App Store și Google Pay ≠ Google Play: Apple Pay / Google Pay sunt plăți cu cardul (comision bancar, nu se scade); "
                   "App Store / Google Play rețin un comision de magazin, care se scade la valoarea efectivă.")
cs[f"A{r - 1}"].font = NOTE
widths(cs, {"A": 34, "B": 11, "C": 18, "D": 12, "E": 20, "F": 18, "G": 18, "H": 10})

# =====================================================================
# 6. Lista vânzărilor
# =====================================================================
lv = wb.create_sheet("Lista vânzărilor", 5)
title(lv, "Lista vânzărilor", "Fără date personale ale spectatorilor • fiecare rând = un rând din „Calcul tranzacții”")
lmap = [("Data", "AD", "dd.mm.yyyy hh:mm"), ("Transaction ID", "A", None), ("Film", "AE", None), ("Titular ID", "C", None),
        ("Regim", "H", None), ("Canal de plată", "AG", None), ("Preț", "I", MONEY), ("Bonus", "J", MONEY),
        ("Rambursare", "K", MONEY), ("Deduceri admise", "M", MONEY), ("TVA colectată", "P", MONEY),
        ("Baza de repartizare", "S", MONEY), ("Cota", "Q", PCT), ("Remunerație", "T", MONEY), ("Impozit reținut", "Y", MONEY),
        ("Suma netă", "Z", MONEY), ("Statut", "AI", None), ("Decontare", "AH", None), ("Validare", "AC", None)]
header_row(lv, 4, [m[0] for m in lmap], height=36)
for i in range(len(tx)):
    r = 5 + i
    for j, (_, src, fmt) in enumerate(lmap):
        col = lv.cell(row=r, column=j + 1).column_letter
        font = GREEN if src == "Z" else RED if src in ("J", "K", "M", "Y") else BLACK
        put(lv, f"{col}{r}", f"={CALC}!{src}{2 + i}", font, fmt)
tr = 5 + len(tx)
put(lv, f"A{tr}", "TOTAL", BOLD, fill=TOT_FILL)
for j, (_, src, fmt) in enumerate(lmap):
    col = lv.cell(row=tr, column=j + 1).column_letter
    if fmt == MONEY:
        put(lv, f"{col}{tr}", f"=SUM({col}5:{col}{tr - 1})", BOLD, MONEY, fill=TOT_FILL)
    elif j > 0:
        put(lv, f"{col}{tr}", None, fill=TOT_FILL)
put(lv, f"A{tr + 1}", "Verificare: preț total = „Calcul tranzacții”", NOTE, border=False)
put(lv, f"G{tr + 1}", f'=IF(ROUND(G{tr}-SUM({ccol("I")}),2)=0,"OK","EROARE")', BOLD, border=False)
lv[f"A{tr + 3}"] = ("Suma netă din listă include și rândurile NEVALIDATE (marcate roșu în „Calcul tranzacții”); acestea nu intră în "
                    "totalurile de plată până la completarea datelor fiscale.")
lv[f"A{tr + 3}"].font = NOTE
widths(lv, {"A": 16, "B": 11, "C": 16, "D": 9, "E": 9, "F": 18, "Q": 11, "R": 18, "S": 30})
for col in "GHIJKLMNOP":
    lv.column_dimensions[col].width = 12
LV_TOTAL = tr

# =====================================================================
# 10. Teste fiscale
# =====================================================================
tf = wb.create_sheet("Teste fiscale")
title(tf, "Teste fiscale — cele șase scenarii și testele suplimentare (spec. §10–§11)",
      "Aceleași formule ca în „Calcul tranzacții” • albastru = date de test • coloanele „Așteptat” sunt valorile din specificație")
tcols2 = ["Test", "Descriere", "Tip", "Rezidență", "Plătitor TVA", "TVA deductibilă", "Regim", "P", "B", "R", "V",
          "D", "BF", "Cota TVA", "TVAc", "CT", "TVA exclusă", "BR", "RT", "Cota TVA factură", "TVAt", "TVAd",
          "Cota IR", "IR", "ST", "RA", "Rezultat agregator", "Validare",
          "Așteptat BR", "Așteptat RT", "Așteptat TVAt", "Așteptat IR", "Așteptat ST", "Așteptat RA", "Așteptat TVAd",
          "Așteptat rezultat agregator", "REZULTAT"]
header_row(tf, 4, tcols2, height=40)
tests = [
    # id, desc, type, res, vatpayer, deductible, regime, P, B, R, D, CT, invoiceVAT, IR rate, expected (BR,RT,TVAt,IR,ST,RA,TVAd,AGG) or "NEVALIDAT"
    ("S1", "RM • PJ plătitor TVA, TVA deductibilă", "PJ", "RM", "DA", "DA", "RM", 120, 0, 0, 0, 0.5, 0.2, 0, (120, 60, 10, 0, 60, 60, 10, 50)),
    ("S2", "RM • PJ neplătitor TVA", "PJ", "RM", "NU", "NU", "RM", 120, 0, 0, 0, 0.5, 0, 0, (100, 50, 0, 0, 50, 50, 0, 50)),
    ("S3", "RM • PF rezidentă, reținere 12%", "PF", "RM", "NU", "NU", "RM", 120, 0, 0, 0, 0.5, 0, 0.12, (100, 50, 0, 6, 44, 50, 0, 50)),
    ("S4", "Export • PJ plătitor TVA, TVA deductibilă", "PJ", "RM", "DA", "DA", "EXPORT", 120, 0, 0, 0, 0.5, 0.2, 0, (120, 60, 10, 0, 60, 60, 10, 70)),
    ("S5", "Export • PJ neplătitor TVA", "PJ", "RM", "NU", "NU", "EXPORT", 120, 0, 0, 0, 0.5, 0, 0, (120, 60, 0, 0, 60, 60, 0, 60)),
    ("S6", "Export • PF rezidentă, reținere 12%", "PF", "RM", "NU", "NU", "EXPORT", 120, 0, 0, 0, 0.5, 0, 0.12, (120, 60, 0, 7.2, 52.8, 60, 0, 60)),
    ("S-D", "RM • PJ plătitor TVA, TVA NEdeductibilă (§8.5.D)", "PJ", "RM", "DA", "NU", "RM", 120, 0, 0, 0, 0.5, 0.2, 0, (100, 50, 8.33, 0, 50, 50, 0, 50)),
    ("TEST 1", "Cotă 40% • RM • PJ neplătitor TVA", "PJ", "RM", "NU", "NU", "RM", 120, 0, 0, 0, 0.4, 0, 0, (100, 40, 0, 0, 40, 60, 0, 60)),
    ("TEST 2", "Deduceri admise 36 • export • PJ neplătitor", "PJ", "RM", "NU", "NU", "EXPORT", 120, 0, 0, 36, 0.5, 0, 0, (84, 42, 0, 0, 42, 42, 0, 42)),
    ("TEST 3", "Comision bancar 3 (NU se deduce) • RM • PJ neplătitor", "PJ", "RM", "NU", "NU", "RM", 120, 0, 0, 0, 0.5, 0, 0, (100, 50, 0, 0, 50, 50, 0, 50)),
    ("TEST 4", "Rambursare integrală 120 • RM • PJ neplătitor", "PJ", "RM", "NU", "NU", "RM", 120, 0, 120, 0, 0.5, 0, 0, (0, 0, 0, 0, 0, 0, 0, 0)),
    ("TEST 6", "Statut TVA necompletat • PJ", "PJ", "RM", None, None, "RM", 120, 0, 0, 0, 0.5, 0, 0, "NEVALIDAT"),
    ("§15 a", "Exemplu §15 • vânzări RM 7.200 • PJ plătitor TVA", "PJ", "RM", "DA", "DA", "RM", 7200, 0, 0, 0, 0.5, 0.2, 0, (7200, 3600, 600, 0, 3600, 3600, 600, 3000)),
    ("§15 b", "Exemplu §15 • export 4.800 • PJ plătitor TVA", "PJ", "RM", "DA", "DA", "EXPORT", 4800, 0, 0, 0, 0.5, 0.2, 0, (4800, 2400, 400, 0, 2400, 2400, 400, 2800)),
]
for i, t in enumerate(tests):
    r = 5 + i
    (tid, desc, typ, res, vp, ded, reg, P_, B_, R_, D_, CT_, UV, XR, exp) = t
    vals = {"A": tid, "B": desc, "C": typ, "D": res, "E": vp, "F": ded, "G": reg, "H": P_, "I": B_, "J": R_, "L": D_, "P": CT_,
            "T": UV, "W": XR}
    f_ = {
        "K": f"=H{r}-I{r}-J{r}",
        "M": f'=H{r}-J{r}-IF({P_BONUS}="DA",0,I{r})',
        "N": f'=IF(G{r}="RM",{P_VAT},IF(G{r}="EXPORT",0,""))',
        "O": f"=ROUND(M{r}*N{r}/(1+N{r}),2)",
        "Q": f'=IF(AND(C{r}="PJ",E{r}="DA",F{r}="DA"),0,O{r})',
        "R": f"=K{r}-L{r}-Q{r}",
        "S": f"=ROUND(R{r}*P{r},2)",
        "U": f"=ROUND(S{r}*T{r}/(1+T{r}),2)",
        "V": f'=IF(F{r}="DA",U{r},0)',
        "X": f"=ROUND(S{r}*W{r},2)",
        "Y": f"=S{r}-X{r}",
        "Z": f"=R{r}-S{r}",
        "AA": f"=K{r}-L{r}-S{r}-O{r}+V{r}",
        "AB": (f'=IF(OR(C{r}="",D{r}="",E{r}="",F{r}="",P{r}=""),"NEVALIDAT: date fiscale lipsă",IF(D{r}<>"RM","NEVALIDAT: titular nerezident",'
               f'IF(AND(C{r}="PF",E{r}="DA"),"NEVALIDAT: regim neacoperit",IF(AND(F{r}="DA",E{r}<>"DA"),"NEVALIDAT: TVA deductibilă fără statut",'
               f'IF(K{r}<0,"NEVALIDAT: bonus + rambursare > preț","OK")))))'),
    }
    for col in ["A", "B", "C", "D", "E", "F", "G", "H", "I", "J", "K", "L", "M", "N", "O", "P", "Q", "R", "S", "T", "U", "V", "W", "X", "Y", "Z", "AA", "AB"]:
        fmt = PCT if col in ("N", "P", "T", "W") else None if col in ("A", "B", "C", "D", "E", "F", "G", "AB") else MONEY
        if col in vals:
            put(tf, f"{col}{r}", vals[col], BLUE, fmt, align=WRAP if col == "B" else None)
        else:
            put(tf, f"{col}{r}", f_[col], GREEN if col == "Y" else BLACK, fmt)
    exp_cols = ["AC", "AD", "AE", "AF", "AG", "AH", "AI", "AJ"]
    got_cols = ["R", "S", "U", "X", "Y", "Z", "V", "AA"]
    if exp == "NEVALIDAT":
        for c in exp_cols:
            put(tf, f"{c}{r}", "—", BLUE, align=Alignment(horizontal="center"))
        put(tf, f"AK{r}", f'=IF(LEFT(AB{r},9)="NEVALIDAT","PASS","FAIL")', BOLD, align=Alignment(horizontal="center"))
    else:
        for c, v in zip(exp_cols, exp):
            put(tf, f"{c}{r}", v, BLUE, MONEY)
        cond = ",".join(f"ROUND({g}{r}-{e}{r},2)=0" for g, e in zip(got_cols, exp_cols))
        put(tf, f"AK{r}", f'=IF(AND(AB{r}="OK",{cond}),"PASS","FAIL")', BOLD, align=Alignment(horizontal="center"))
TEST_LAST = 4 + len(tests)
r = TEST_LAST + 1
tf[f"B{r}"] = "TEST 3: comisionul bancar de 3 MDL se plătește din partea agregatorului → agregator după comision ="
tf[f"B{r}"].font = NOTE
put(tf, f"Z{r}", f"=Z{5 + 9}-3", BLACK, MONEY)
tf[f"B{r + 1}"] = "S-D: scenariul §8.5.D nu are valori în §10; valorile așteptate sunt calculate de noi după §8.5.D, §8.7, §8.8 — DE CONFIRMAT de beneficiar."
tf[f"B{r + 1}"].font = RED

# TEST 5 — minimum payout over two months
r = TEST_LAST + 4
tf[f"A{r}"] = "TEST 5 — prag minim de plată (art. 6.34) • aceleași formule ca în „Titulari”"
tf[f"A{r}"].font = Font(name=F, bold=True, size=12, color=NAVY)
header_row(tf, r + 1, ["Luna", "Sold precedent", "Remunerație netă curentă", "Plăți efectuate", "În curs de decontare",
                       "Total acumulat", "Exigibil", "Prag", "Contract încetat", "DISPONIBIL", "Sold reportat",
                       "Așteptat disponibil", "Așteptat sold", "REZULTAT"], col=1, height=40)
months = [("Luna 1", 0, 850, 0, 0, 1000, "NU", 0, 850), ("Luna 2", None, 200, 0, 0, 1000, "NU", 1050, 0),
          ("Ex. §14.5", 300, 800, 0, 0, 1000, "NU", 1100, 0), ("Încetare contract", 0, 400, 0, 0, 1000, "DA", 400, 0)]
for i, (lbl, sp, rc, pe, ic, prag, done, e_av, e_sold) in enumerate(months):
    rr = r + 2 + i
    put(tf, f"A{rr}", lbl, BOLD)
    put(tf, f"B{rr}", f"=K{rr - 1}" if sp is None else sp, BLACK if sp is None else BLUE, MONEY)
    put(tf, f"C{rr}", rc, BLUE, MONEY)
    put(tf, f"D{rr}", pe, BLUE, MONEY)
    put(tf, f"E{rr}", ic, BLUE, MONEY)
    put(tf, f"F{rr}", f"=B{rr}+C{rr}-D{rr}", BLACK, MONEY)
    put(tf, f"G{rr}", f"=F{rr}-E{rr}", BLACK, MONEY)
    put(tf, f"H{rr}", prag, BLUE, MONEY)
    put(tf, f"I{rr}", done, BLUE)
    put(tf, f"J{rr}", f'=IF(OR(I{rr}="DA",G{rr}>=H{rr}),MAX(0,G{rr}),0)', GREEN, MONEY)
    put(tf, f"K{rr}", f"=F{rr}-J{rr}", BLACK, MONEY)
    put(tf, f"L{rr}", e_av, BLUE, MONEY)
    put(tf, f"M{rr}", e_sold, BLUE, MONEY)
    put(tf, f"N{rr}", f'=IF(AND(ROUND(J{rr}-L{rr},2)=0,ROUND(K{rr}-M{rr},2)=0),"PASS","FAIL")', BOLD, align=Alignment(horizontal="center"))
T5_FIRST, T5_LAST = r + 2, r + 1 + len(months)

# Reconciliation of the DEMO data
r = T5_LAST + 3
tf[f"A{r}"] = "Reconcilierea datelor DEMO (tranzacții ↔ filme ↔ titulari ↔ listă)"
tf[f"A{r}"].font = Font(name=F, bold=True, size=12, color=NAVY)
header_row(tf, r + 1, ["Verificare", "Regula", "Valoare A", "Valoare B", "REZULTAT"], col=1, height=30)
T_TOT = T_LAST + 1
recs = [
    ("R1", "Σ preț: Calcul = Pe filme", f"=SUM({ccol('I')})", f"='Pe filme'!F{PF_TOTAL}"),
    ("R2", "Σ preț: Calcul = Titulari", f"=SUM({ccol('I')})", f"=Titulari!H{T_TOT}"),
    ("R3", "Σ preț: Calcul = Lista vânzărilor", f"=SUM({ccol('I')})", f"='Lista vânzărilor'!G{LV_TOTAL}"),
    ("R4", "Σ BR validat: Calcul = Pe filme", f"=SUMIFS({ccol('S')},{OK})", f"='Pe filme'!K{PF_TOTAL}"),
    ("R5", "Σ BR validat: Calcul = Titulari", f"=SUMIFS({ccol('S')},{OK})", f"=Titulari!I{T_TOT}"),
    ("R6", "Σ ST validat: Pe filme = Titulari", f"='Pe filme'!P{PF_TOTAL}", f"=Titulari!N{T_TOT}"),
    ("R7", "Σ ST validat: Calcul = Titulari", f"=SUMIFS({ccol('Z')},{OK})", f"=Titulari!N{T_TOT}"),
    ("R8", "RT + RA = BR (toate tranzacțiile validate)", f"=SUMIFS({ccol('T')},{OK})+SUMIFS({ccol('AA')},{OK})", f"=SUMIFS({ccol('S')},{OK})"),
    ("R9", "Fiecare rând: V − D − TVA exclusă − BR = 0", f"=SUMPRODUCT(ABS({ccol('L')}-{ccol('M')}-{ccol('R')}-{ccol('S')}))", "=0"),
    ("R10", "Fiecare rând: RT − IR − ST = 0", f"=SUMPRODUCT(ABS({ccol('T')}-{ccol('Y')}-{ccol('Z')}))", "=0"),
    ("R11", "Disponibil + sold reportat = total acumulat (toți titularii)", f"=Titulari!Y{T_TOT}+Titulari!Z{T_TOT}", f"=Titulari!T{T_TOT}"),
    ("R12", "Rezumat: toate verificările OK", f'=COUNTIF(Rezumat!B{CHECK_FIRST}:B{CHECK_LAST},"OK")', f"={len(checks)}"),
]
for i, (rid, rule, a, b) in enumerate(recs):
    rr = r + 2 + i
    put(tf, f"A{rr}", rid, BOLD)
    put(tf, f"B{rr}", rule)
    put(tf, f"C{rr}", a, BLACK, MONEY)
    put(tf, f"D{rr}", b, BLACK, MONEY)
    put(tf, f"E{rr}", f'=IF(ROUND(C{rr}-D{rr},2)=0,"PASS","FAIL")', BOLD, align=Alignment(horizontal="center"))
REC_FIRST, REC_LAST = r + 2, r + 1 + len(recs)

r = REC_LAST + 2
put(tf, f"A{r}", "TOATE TESTELE", Font(name=F, bold=True, size=12, color=NAVY), border=False)
put(tf, f"B{r}", (f'=IF(COUNTIF(AK5:AK{TEST_LAST},"PASS")+COUNTIF(N{T5_FIRST}:N{T5_LAST},"PASS")+COUNTIF(E{REC_FIRST}:E{REC_LAST},"PASS")='
                  f'{len(tests) + len(months) + len(recs)},"TRECUTE ("&{len(tests) + len(months) + len(recs)}&" din "&{len(tests) + len(months) + len(recs)}&")","EȘUATE: "&'
                  f'({len(tests) + len(months) + len(recs)}-COUNTIF(AK5:AK{TEST_LAST},"PASS")-COUNTIF(N{T5_FIRST}:N{T5_LAST},"PASS")-COUNTIF(E{REC_FIRST}:E{REC_LAST},"PASS")))'),
    Font(name=F, bold=True, size=12), border=False)
ALL_TESTS_CELL = f"B{r}"
for rng in (f"AK5:AK{TEST_LAST}", f"N{T5_FIRST}:N{T5_LAST}", f"E{REC_FIRST}:E{REC_LAST}"):
    first = rng.split(":")[0]
    tf.conditional_formatting.add(rng, FormulaRule(formula=[f'{first}="PASS"'], fill=PatternFill("solid", fgColor="DCFCE7"), font=Font(color="008000", bold=True)))
    tf.conditional_formatting.add(rng, FormulaRule(formula=[f'{first}="FAIL"'], fill=PatternFill("solid", fgColor="FDE2E2"), font=Font(color="C00000", bold=True)))
widths(tf, {"A": 11, "B": 44})
for i in range(3, 38):
    from openpyxl.utils import get_column_letter
    tf.column_dimensions[get_column_letter(i)].width = 11
tf.column_dimensions["AB"].width = 26
tf.freeze_panes = "C5"

# =====================================================================
# 7. Explicații
# =====================================================================
ex = wb.create_sheet("Explicații", 6)
title(ex, "Cum se citește raportul", "Termeni, formule, culori și puncte care așteaptă validare")
r = 4
header_row(ex, r, ["Termen / variabilă", "Explicație"], height=24)
terms = [
    ("Valoarea totală a achizițiilor (P)", "Prețul tuturor cumpărărilor filmelor tale, cu TVA inclus, inclusiv partea plătită cu bonus."),
    ("Bonus promoțional (B)", "Credit oferit gratuit de Filmoteca.md. Nu este venit monetar și nu se împarte (art. 6.4)."),
    ("Rambursare monetară (R)", "Bani întorși spectatorului. Tranzacția rambursată se regularizează: remunerația devine 0."),
    ("Valoare monetară netă (V)", "V = P − B − R: banii încasați efectiv."),
    ("Deduceri comerciale admise (D)", "Comisionul EFECTIV al App Store / Google Play + costul efectiv de conversie valutară + alte deduceri din contract. Comisioanele bancare (Visa, Mastercard, MIA, Apple Pay, Google Pay, PayNet) NU se deduc."),
    ("Bază brută fiscală (BF)", "Baza pe care se calculează TVA la vânzare. În DEMO: P − R − B (bonusul exclus) — comutatorul din „Parametri fiscali” (DE VALIDAT, §17.A)."),
    ("TVA colectată (TVAc)", "TVAc = BF × cota / (1 + cota). La 120 MDL cu TVA 20% inclusă: 20 MDL. La export: 0."),
    ("TVA exclusă din BR", "0 pentru PJ plătitor TVA cu TVA deductibilă pentru agregator; în toate celelalte cazuri = TVAc."),
    ("Baza de repartizare (BR)", "BR = V − D − TVA exclusă. Se împarte între titular și agregator."),
    ("Cota titularului (CT) / agregatorului (CA)", "Din contractul filmului, valabil la data tranzacției. CA = 100% − CT."),
    ("Remunerația titularului (RT)", "RT = BR × CT. Pentru titularul plătitor TVA include TVA din factura lui (nu se adaugă peste)."),
    ("TVA factura titularului (TVAt)", "TVAt = RT × cota TVA titular / (1 + cota). 0 pentru neplătitori."),
    ("TVA deductibilă (TVAd)", "TVAd = TVAt dacă e deductibilă pentru agregator, altfel 0. Aici este ESTIMATĂ; devine efectivă la primirea facturii fiscale."),
    ("Impozit reținut la sursă (IR)", "IR = RT × cota (12% pentru PF rezidentă). Se virează la buget în numele titularului."),
    ("Suma netă cuvenită (ST)", "ST = RT − IR. TVA din factura titularului nu se scade din suma transferată."),
    ("Partea contractuală a agregatorului (RA)", "RA = BR − RT. Nu este profitul net al agregatorului."),
    ("Rezultat agregator înainte de cheltuieli", "Rezultat = V − D − RT − TVAc + TVAd. Indicator intern de verificare."),
    ("Disponibil pentru plată", "Sold precedent + suma netă curentă − plăți efectuate − sume în curs de decontare, dacă depășește pragul minim (1.000 MDL implicit) sau contractul a încetat."),
    ("În curs de decontare", "Sumele încă neîncasate de la intermediari (ex. Apple). Rămân cuvenite, dar se plătesc după încasare."),
    ("Export", "Serviciu livrat spectatorului în afara RM, după clasificarea fiscală a tranzacției. TVA 0%."),
]
for label, text in terms:
    r += 1
    put(ex, f"A{r}", label, BOLD, align=WRAP)
    put(ex, f"B{r}", text, BLACK, align=WRAP)
r += 2
header_row(ex, r, ["Regulă de calcul", "Cum se aplică"], height=24)
rules = [
    ("Rotunjire", "La 2 zecimale, „jumătate în sus” (ROUND), la nivel de tranzacție, după fiecare pas care înmulțește sau împarte (TVAc, RT, TVAt, IR). Totalurile sunt sume ale valorilor rotunjite, deci se reconciliază exact. Aceeași regulă se aplică în backend (aritmetică zecimală, nu virgulă mobilă)."),
    ("Tranzacții nevalidate", "Dacă lipsesc date fiscale obligatorii, rândul e marcat „NEVALIDAT” (roșu) și nu intră în totalurile financiare și nici în suma de plată până la completare."),
    ("Rapoarte închise", "Un raport lunar închis nu se modifică. O rambursare ulterioară se înregistrează ca regularizare în luna în care are loc."),
]
for label, text in rules:
    r += 1
    put(ex, f"A{r}", label, BOLD, align=WRAP)
    put(ex, f"B{r}", text, BLACK, align=WRAP)
r += 2
header_row(ex, r, ["Culoare", "Semnificație"], height=24)
for label, font, text in [("Albastru", BLUE, "date de intrare și parametri modificabili"), ("Negru", BLACK, "rezultate calculate prin formule"),
                          ("Verde", GREEN, "sume nete cuvenite titularului"), ("Roșu", RED, "deduceri, rambursări, impozite și erori de validare")]:
    r += 1
    put(ex, f"A{r}", label, font)
    put(ex, f"B{r}", text)
r += 2
header_row(ex, r, ["Punct DE VALIDAT (§17)", "Cum este tratat în DEMO (provizoriu)"], height=24)
for label, text in [
    ("A. Tratamentul fiscal al bonusurilor", "Bonusul nu intră în V. Pentru TVA: comutator în „Parametri fiscali” (implicit NU = bonusul nu intră în BF, ca în sistemul actual)."),
    ("B. Momentul TVA la suplinirea portofelului", "TVA se calculează la cumpărarea filmului, nu la suplinire (ca în sistemul actual)."),
    ("C. Atribuirea creditelor consumate", "Sistemul actual consumă întâi bonusul, apoi creditele App Store, apoi banii proprii (cele mai vechi primele). Necesită aprobare."),
    ("D. App Store / Google Play", "Comisionul și conversia se introduc la valoarea efectivă, per tranzacție; în DEMO sunt simulate. BF = prețul, ca la celelalte canale."),
    ("E. Titulari nerezidenți", "Calcul marcat NEVALIDAT, fără formulă automată."),
    ("F. Comisioane nerecuperabile la rambursări", "Suportate de agregator; nu afectează titularul (rambursarea integrală anulează remunerația)."),
]:
    r += 1
    put(ex, f"A{r}", label, BOLD, align=WRAP)
    put(ex, f"B{r}", text, BLACK, align=WRAP)
widths(ex, {"A": 42, "B": 120})

# sheet order as in spec §13
order = ["Rezumat", "Pe filme", "Titulari", "Pe zile", "Cum s-a vândut", "Lista vânzărilor", "Explicații",
         "Parametri fiscali", "Calcul tranzacții", "Teste fiscale"]
wb._sheets = [wb[n] for n in order]
wb.active = 0
for ws in wb.worksheets:
    ws.sheet_view.showGridLines = False
    ws.sheet_properties.tabColor = {"Parametri fiscali": "0000FF", "Calcul tranzacții": "17324D", "Teste fiscale": "008000"}.get(ws.title, "087E83")
wb.calculation.fullCalcOnLoad = True
wb.save(OUT)
print("saved", OUT, "tests cell", ALL_TESTS_CELL)
