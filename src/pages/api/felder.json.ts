import type { APIRoute } from 'astro';
import { steps, contactTimes } from '../../data/anfrage';

// Fragen und erlaubte Antworten des Formulars „Erstgespräch anfragen“ für den Versand (public/api/senden.php).
// Eine Quelle: Änderungen in data/anfrage.ts gelten nach dem Build automatisch auch für die E-Mail.
export const GET: APIRoute = () => new Response(JSON.stringify({
  schritte: steps.map((s) => ({
    name: s.name,
    frage: s.question,
    optional: !!s.optional,
    optionen: Object.fromEntries(s.options.map((o) => [o.value, { text: o.label, absage: !!o.reject }])),
  })),
  erreichbar: contactTimes,
}), { headers: { 'Content-Type': 'application/json; charset=utf-8' } });
