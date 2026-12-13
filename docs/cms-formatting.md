# Formatarea paginilor CMS

Editorul păstrează culorile, spațierea, tabelele și stilurile inline permise.
Proprietățile tabelelor și celulelor se editează din bara contextuală a tabelului.
Pagina publică folosește fundalul FILMOTECA și permite derularea tabelelor late
în interiorul paginii pe telefon.

Pentru o pagină nouă, butonul **Șablon politică de prețuri** inserează un model
în limba selectată (RO/RU/EN). Pentru o pagină existentă, păstrează conținutul și
folosește **Inserează tarife dinamice** în locul tabelului de prețuri manual.
Blocul este adăugat la final; poate fi mutat în locul dorit din editor.

În modul **Source**, marcajul trebuie să fie într-un paragraf separat:

```html
<p>[[price-plans]]</p>
```

La afișarea paginii, API-ul generează tabelul din toate planurile de preț,
ordonate după `sort_order`, apoi ID. Sunt afișate numele public, calitatea,
tipul accesului, durata în ore sau zile și suma cu moneda planului. Numele
public folosește aceeași regulă ca ofertele: `display_name`, cu fallback la
`name`. Descrierile administrative nu sunt publicate. Crearea, modificarea și
ștergerea unui plan se reflectă la următoarea încărcare a paginii, inclusiv când
textul CMS este în cache. Nu sunt necesare actualizări manuale ale tarifelor în CMS.

Clase disponibile în sursa HTML:

| Clasă | Rezultat |
| --- | --- |
| `cms-cards` | Grilă de carduri; o coloană pe telefon |
| `cms-card` | Card cu chenar roșu |
| `cms-card cms-card-gold` | Card cu chenar auriu |
| `cms-callout` | Casetă pentru informații evidențiate |
| `cms-gold` | Text auriu |
| `cms-muted` | Text secundar |

```html
<div class="cms-cards">
  <div class="cms-card"><h3>Informații</h3><p>Text editabil.</p></div>
  <div class="cms-card cms-card-gold"><h3>Detalii</h3><p>Text editabil.</p></div>
</div>
```

Stilurile inline acceptă proprietăți de prezentare pentru culori, fonturi,
spațiere, chenare și grile. Scripturile, evenimentele HTML, formularele,
iframe-urile, CSS-ul extern sau din `<style>`, URL-urile din CSS, poziționarea,
marginile negative și clasele utilitare ale aplicației sunt eliminate.
Stilurile paginii nu pot modifica interfața din afara articolului.

Formatarea eliminată la salvări anterioare trebuie introdusă din nou din HTML-ul
original sau refăcută cu șablonul. Codul eliminat nu poate fi reconstruit automat.
Ruta `/politica-de-preturi` este pagina statică de rezervă; conținutul editabil
din CMS este publicat la `/page/{slug}`, conform URL-ului afișat în editor.
