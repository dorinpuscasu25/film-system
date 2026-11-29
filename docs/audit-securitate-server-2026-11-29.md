# Audit de securitate — server filmoteca.md (80.241.208.77)

Data auditului: 29.11.2026. Audit doar în citire: nu s-a modificat nimic pe server.
Orele din baza de date sunt UTC; cele din nginx/SSH sunt ora Moldovei (UTC+1).

## Concluzie pe scurt

- **Atacul a fost prin aplicație, nu prin server.** Nu există urme de acces la nivel de sistem: niciun user sau cheie SSH străină, niciun cron sau serviciu nou, niciun proces suspect, niciun fișier PHP plantat în containere.
- **Atacatorul a descărcat baza de date completă** (27.11, 17:26). E o scurgere de date personale: emailuri, hash-uri de parole, adrese de facturare, istoricul plăților.
- Serverul are breșe de configurare grave care trebuie închise imediat, enumerate mai jos.

## Cronologia atacului (27.11.2026, UTC)

| Ora | Ce s-a întâmplat |
|---|---|
| 15:22–16:16 | 11 conturi de test (`recon.tester…@gmail.com`, `zz-html-test-31337@example.com`, `Banner Tester` …), id-uri 39–49 |
| ~16:00–16:22 | ~100 de login-uri eșuate, apoi login reușit ca `admin@filmoteca.md` (parola din seed) |
| 16:24 | Creează pagina CMS `this-site-was-easy-to-hack` (id 8) |
| **16:26** | **Descarcă `database-film_md.dump` din backup-ul 44 (26.11)** |
| 16:52–16:59 | Modifică setările SEO, golește Google Analytics ID-ul, schimbă pagina de termeni |
| 17:06–17:10 | Editează pagina 8 și pagina „Termeni și condiții” (id 1); ultimele token-uri |

Alte încercări ale atacatorului, fără succes:
- SQL injection (`/admin/content/1 AND 1=1`): interogările sunt parametrizate.
- Plățile altor useri (`top-ups/1,2,3,999`): există verificare de proprietar.
- Brute force pe codurile de înregistrare: 189 de erori 500 pe `register/verify`.

Ce **nu** a făcut:
- Nicio ajustare de sold, cumpărătură sau alimentare. Doar 3 × 19 MDL bonus de bun venit pe conturile lui.
- Nu a configurat rclone și nu a trimis backup-uri în altă parte.
- Nu a modificat utilizatori sau roluri.

29.11, 09:53–09:58 UTC: contul `dorinpuscasu25@gmail.com` a devenit Admin, `admin@filmoteca.md` a fost retrogradat la Viewer, iar backup-ul 45 a fost descărcat. Confirmat de proprietar: a fost el.

Pe 27.11 nu a reușit niciun login SSH; există doar încercări respinse. Ca admin în aplicație, atacatorul nu avea cum să ruleze comenzi pe server: rclone nu a fost configurat.

IP-ul real al atacatorului nu se poate afla: nginx înregistrează doar IP-urile Cloudflare.

## Probleme găsite (în ordinea priorității)

### Critic
1. **Token-urile atacatorului sunt încă valide până pe 04.12**: token-uri 261–266 (user 1), 255–260 (user 45, 48, 49). Se șterg la deploy-ul cu migrarea nouă sau manual acum.
2. **`APP_ENV=local`, `APP_DEBUG=true` în producție.**
   - Erorile afișează stack trace, căi și interogări SQL.
   - Toate protecțiile de producție sunt oprite: politica de parolă, blocarea `db:seed`, blocarea comenzilor distructive.
3. **Firewall oprit (ufw inactive, INPUT ACCEPT).** API-ul răspunde direct pe `http://80.241.208.77:8000`, fără HTTPS și fără Cloudflare. Storefront-ul și adminul răspund la fel pe 4173/4174.
4. **SSH root cu parolă**: 344.740 de încercări eșuate de parolă în 4 săptămâni, fără fail2ban.
5. **Baza de date a fost exfiltrată**: notificare utilizatori și autoritate (Legea 133/2011, CNPDCP), rotirea secretelor.

### Important
6. 66 de actualizări de pachete în așteptare și restart necesar (kernel).
7. nginx nu înregistrează IP-ul real (lipsește `real_ip` pentru Cloudflare), `server_tokens` e activ, nu are rate limiting. Originea acceptă trafic direct, nu doar de la Cloudflare.
8. `nginx: 768 worker_connections are not enough` (7.367 de ori pe 27.11): serverul a cedat sub atac.
9. `.env` are permisiuni 644 (citibil de oricine pe host). Redis e fără parolă (doar pe localhost), cheia Meilisearch are 9 caractere.
10. Containerele `queue`, `scheduler`, `backup-worker` sunt „unhealthy” de 9 zile.
11. `LOG_LEVEL=debug` în producție.

### Ce e în regulă
- Postgres, Redis și Meilisearch ascultă doar pe 127.0.0.1.
- Certificatele TLS sunt valide până în feb. 2027, iar actualizările automate de securitate sunt active.
- Fișierele aplicației din containere sunt identice cu imaginea, inclusiv `frankenphp-worker.php` (md5 identic cu cel din Octane).
- Binarele de sistem corespund pachetelor (`dpkg --verify` curat). Singurele fișiere SUID schimbate recent sunt `sudo` și `ssh-keysign`, din actualizări.
- Istoricul root nu conține comenzi suspecte și nu e modificat după 19.11.

### De confirmat
Login-urile SSH reușite cu parolă din noiembrie, toate pe root:
- 89.149.85.69 (03.11, 06.11)
- 94.243.71.79 (06.11, 13:43)
- 89.149.89.94 (14.11)
- 37.233.30.72 (19.11, 11:24 și 13:05)

Dacă vreunul nu ești tu, serverul trebuie considerat compromis și reinstalat.

## Plan de remediere

### Acum (azi)
1. Deploy cu modificările de securitate din cod. Migrarea revocă toate token-urile și forțează schimbarea parolei.
2. În `.env`:
   - `APP_ENV=production`, `APP_DEBUG=false`, `LOG_LEVEL=warning`
   - `TRUSTED_PROXIES=127.0.0.1` (nginx de pe host)
   - `AUTH_EMAIL_2FA=all`
   - `chmod 600 .env`
3. Firewall: deschise doar 22, 80, 443. Porturile Docker se leagă la `127.0.0.1:8000`, `127.0.0.1:4173`, `127.0.0.1:4174` în docker-compose, pentru că Docker ocolește ufw.
4. SSH: `PasswordAuthentication no`, `PermitRootLogin prohibit-password`, plus fail2ban.
5. Ștergerea conturilor atacatorului (39–49) și a paginii 8. Verificarea paginii „Termeni” (id 1) față de backup-ul 44 și refacerea setărilor SEO și GA4.

### Secrete de rotit (DB-ul a fost descărcat; serverul nu pare compromis)
- **Obligatoriu:** `APP_KEY`. Cu el se semnează link-urile de backup și se criptează setările. Rotește-l cu `APP_PREVIOUS_KEYS`, ca datele criptate existente să rămână lizibile.
- **Recomandat:** cheile din integrări pe care atacatorul le-ar fi putut vedea în setările din DB: Bunny, Cloudflare, Mailgun, CyberSource, PayFilmoteca, R2/AWS.
- Parolele DB/Redis: recomandat. Nu sunt expuse în exterior, dar sunt slabe sau goale.

### Săptămâna asta
- `apt upgrade` și reboot.
- nginx: `real_ip` pentru Cloudflare, `server_tokens off`, `limit_req` pe `/api/v1/auth/`, `worker_connections` crescut.
- Origine accesibilă doar de la IP-urile Cloudflare (sau Cloudflare Tunnel).
- Cloudflare: WAF și rate limiting pe `/api/v1/auth/*`.
- Reparat healthcheck-urile containerelor.
- Notificarea utilizatorilor despre scurgerea de date.

## Remedieri aplicate pe server (29.11.2026)

- SSH doar cu cheie: `PasswordAuthentication no`, `PermitRootLogin prohibit-password`, `MaxAuthTries 3` (`/etc/ssh/sshd_config.d/00-hardening.conf`). Backup la configurația veche: `/root/sshd_config.d.bak-20261129`.
- Firewall (ufw) activ:
  - SSH (22) permis doar de la 37.233.30.72, 37.233.30.73 și 89.149.85.29.
  - 80/443 permise doar de la IP-urile Cloudflare (`/etc/nginx/cloudflare-ips.txt`).
  - Restul porturilor sunt închise.
- Porturile Docker 8000/4173/4174 sunt legate doar la 127.0.0.1, deci nu mai pot fi accesate din internet.
- `.env` (backup în `/root/env-backup-20261129.env`), cu permisiuni `600`:
  - `APP_ENV=production`, `APP_DEBUG=false`, `LOG_LEVEL=warning`
  - `TRUSTED_PROXIES=172.16.0.0/12`, `AUTH_EMAIL_2FA=all`
  - `BACKUP_ENCRYPTION_PASSPHRASE` generat
- nginx (backup în `/root/nginx-backup-20261129`):
  - IP-ul real al vizitatorilor din Cloudflare (`CF-Connecting-IP`)
  - `server_tokens off`, `worker_connections 4096`
  - rate limit pe `/api/v1/auth/` și `/api/v1/invites/`
- Baza de date:
  - 58 de token-uri revocate (admin@ și conturile atacatorului)
  - conturile 1 și 39–49 suspendate
  - pagina 8 depublicată
  - acțiunea înregistrată în `audit_logs` ca `security.incident_containment`
- Reînnoirea certificatelor SSL a fost testată cu firewall-ul activ: merge.

Dacă IP-ul de acasă sau de la lucru se schimbă, accesul SSH se pierde. Intri atunci prin consola VNC de la furnizor (Contabo) și rulezi:

```bash
ufw allow proto tcp from IP_NOU to any port 22
```
