import { existsSync, readFileSync } from 'node:fs';
import { isLocal, mailLogPath } from './env';

/**
 * The emails the API sent, read from:
 *   - local: the API's mail log (MAIL_MAILER=log, MAIL_LOG_CHANNEL=mail → .tmp/mail.log, raw MIME);
 *   - elsewhere: a Mailpit instance at MAILPIT_URL (its HTTP API).
 */
export interface Mail {
  to: string[];
  subject: string;
  html: string;
  text: string;
}

export interface MailQuery {
  to: string;
  subject?: string | RegExp;
  /** Only mails after this mark (from mailbox.mark()). */
  after?: number;
  timeoutMs?: number;
}

// ------------------------------------------------------------------ MIME helpers (enough for Symfony Mailer output)

function decodeQuotedPrintable(input: string): string {
  const bytes: number[] = [];
  const text = input.replace(/=\r?\n/g, '');
  for (let i = 0; i < text.length; i++) {
    const hex = text.slice(i + 1, i + 3);
    if (text[i] === '=' && /^[0-9A-F]{2}$/i.test(hex)) {
      bytes.push(parseInt(hex, 16));
      i += 2;
    } else {
      bytes.push(...Buffer.from(text[i], 'utf8'));
    }
  }
  return Buffer.from(bytes).toString('utf8');
}

/** RFC 2047 encoded words (=?utf-8?Q?...?= / =?utf-8?B?...?=), as Romanian subjects come. */
function decodeHeader(value: string): string {
  return value
    .replace(/\?=\s+=\?/g, '?==?')
    .replace(/=\?([^?]+)\?([QB])\?([^?]*)\?=/gi, (_, _charset, kind: string, data: string) =>
      kind.toUpperCase() === 'B'
        ? Buffer.from(data, 'base64').toString('utf8')
        : decodeQuotedPrintable(data.replace(/_/g, ' ')),
    );
}

function splitHeaders(block: string): [Record<string, string>, string] {
  const index = block.search(/\r?\n\r?\n/);
  const head = index === -1 ? block : block.slice(0, index);
  const body = index === -1 ? '' : block.slice(index).replace(/^\r?\n\r?\n/, '');
  const headers: Record<string, string> = {};
  for (const line of head.replace(/\r?\n[ \t]+/g, ' ').split(/\r?\n/)) {
    const colon = line.indexOf(':');
    if (colon > 0) headers[line.slice(0, colon).trim().toLowerCase()] = line.slice(colon + 1).trim();
  }
  return [headers, body];
}

function decodeBody(headers: Record<string, string>, body: string): string {
  const encoding = (headers['content-transfer-encoding'] ?? '').toLowerCase();
  if (encoding === 'quoted-printable') return decodeQuotedPrintable(body);
  if (encoding === 'base64') return Buffer.from(body.replace(/\s+/g, ''), 'base64').toString('utf8');
  return body;
}

function parseParts(headers: Record<string, string>, body: string, out: { html: string; text: string }): void {
  const type = headers['content-type'] ?? 'text/plain';
  const boundary = /boundary="?([^";]+)"?/i.exec(type)?.[1];
  if (/^multipart\//i.test(type) && boundary) {
    for (const chunk of body.split(`--${boundary}`).slice(1)) {
      if (chunk.startsWith('--')) break;
      const [partHeaders, partBody] = splitHeaders(chunk.replace(/^\r?\n/, ''));
      parseParts(partHeaders, partBody, out);
    }
    return;
  }
  const decoded = decodeBody(headers, body);
  if (/text\/html/i.test(type)) out.html += decoded;
  else if (/text\/plain/i.test(type)) out.text += decoded;
}

export function parseMime(raw: string): Mail {
  const [headers, body] = splitHeaders(raw);
  const out = { html: '', text: '' };
  parseParts(headers, body, out);
  const to = decodeHeader(headers['to'] ?? '')
    .split(',')
    .map((part) => (/<([^>]+)>/.exec(part)?.[1] ?? part).trim().toLowerCase())
    .filter(Boolean);
  return { to, subject: decodeHeader(headers['subject'] ?? ''), html: out.html, text: out.text || out.html.replace(/<[^>]+>/g, ' ') };
}

// ------------------------------------------------------------------ sources

function readLogMails(): Mail[] {
  if (!existsSync(mailLogPath)) return [];
  const log = readFileSync(mailLogPath, 'utf8');
  // Each Monolog entry: "[2026-12-07 20:27:59] local.DEBUG: <raw message>"
  return log
    .split(/^\[\d{4}-\d{2}-\d{2}[ T][^\]]*\] [\w-]+\.DEBUG: /m)
    .slice(1)
    .map((raw) => parseMime(raw.replace(/\s*\[\]\s*\[\]\s*$/, '')));
}

async function readMailpit(): Promise<Mail[]> {
  const base = process.env.MAILPIT_URL?.replace(/\/+$/, '');
  if (!base) throw new Error('MAILPIT_URL is required to read emails outside the local stack (see e2e/README.md)');
  const list = (await (await fetch(`${base}/api/v1/messages?limit=200`)).json()) as { messages: { ID: string }[] };
  // Mailpit lists newest first; keep the log's order (oldest first) so marks work the same.
  const ids = list.messages.map((m) => m.ID).reverse();
  return Promise.all(
    ids.map(async (id) => {
      const m = (await (await fetch(`${base}/api/v1/message/${id}`)).json()) as {
        To: { Address: string }[];
        Subject: string;
        HTML: string;
        Text: string;
      };
      return { to: m.To.map((t) => t.Address.toLowerCase()), subject: m.Subject, html: m.HTML, text: m.Text };
    }),
  );
}

async function allMails(): Promise<Mail[]> {
  return isLocal ? readLogMails() : readMailpit();
}

export const mailbox = {
  /** A position to wait for mails sent after it. */
  async mark(): Promise<number> {
    return (await allMails()).length;
  },

  async find(query: Omit<MailQuery, 'timeoutMs'>): Promise<Mail[]> {
    const to = query.to.toLowerCase();
    return (await allMails()).slice(query.after ?? 0).filter(
      (mail) =>
        mail.to.includes(to) &&
        (query.subject === undefined ||
          (typeof query.subject === 'string' ? mail.subject.includes(query.subject) : query.subject.test(mail.subject))),
    );
  },

  /** The latest matching mail, waiting for it to arrive. */
  async waitFor(query: MailQuery): Promise<Mail> {
    const deadline = Date.now() + (query.timeoutMs ?? 20_000);
    for (;;) {
      const found = await this.find(query);
      if (found.length > 0) return found[found.length - 1];
      if (Date.now() > deadline) {
        throw new Error(`No email to ${query.to}${query.subject ? ` with subject ${query.subject}` : ''} arrived`);
      }
      await new Promise((resolve) => setTimeout(resolve, 300));
    }
  },
};

export function loginCodeFrom(mail: Mail): string {
  const code = /letter-spacing[^>]*>\s*(\d{6})\s*</.exec(mail.html)?.[1] ?? />\s*(\d{6})\s*</.exec(mail.html)?.[1];
  if (!code) throw new Error(`No 6-digit code in "${mail.subject}"`);
  return code;
}

export function acceptLinkFrom(mail: Mail): string {
  const url = /https?:\/\/[^\s"'<>]+\/accept-invite\?token=[A-Za-z0-9]+/.exec(mail.html + mail.text)?.[0];
  if (!url) throw new Error(`No accept-invite link in "${mail.subject}"`);
  return url.replace(/&amp;/g, '&');
}
