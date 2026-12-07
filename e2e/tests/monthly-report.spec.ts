import { expect, test } from '@playwright/test';
import { adminURL, mayMutate } from '../support/env';
import { artisan, canRunArtisan } from '../support/artisan';
import { mailbox } from '../support/mail';
import { mdl, seed } from '../support/seed';

/**
 * `reporting:send-monthly-reports <month>` (scheduled monthly on the 5th): titular A gets exactly
 * its own report, B gets its own, and neither report mentions the other or the buyer.
 */
const m = seed();
const A = m.holders.A;
const B = m.holders.B;

test.skip(!mayMutate, 'Emails every active titular: not run in production');
test.skip(!canRunArtisan(), 'Set E2E_ARTISAN to run artisan on this target');
test.skip(m.buyer === null, 'Needs the seeded sales');

test('each titular receives exactly its own monthly report', async () => {
  const mark = await mailbox.mark();
  // --force: send again even if an earlier run (or the scheduler) already sent this month.
  const output = artisan(['reporting:send-monthly-reports', m.month, '--force']);
  expect(output).toContain(`Rapoarte trimise pentru ${m.month}`);

  const subject = 'Raportul filmelor tale';
  const toA = await mailbox.find({ to: A.email!, after: mark, subject });
  const toB = await mailbox.find({ to: B.email!, after: mark, subject });
  expect(toA, 'titular A reports').toHaveLength(1);
  expect(toB, 'titular B reports').toHaveLength(1);

  const [reportA] = toA;
  const [reportB] = toB;
  expect(reportA.html).toContain(A.name);
  expect(reportA.html).toContain(`Suma netă cuvenită pentru lună: ${mdl(A.statement!.current_net)}`);
  expect(reportA.html).toContain(`${adminURL}/reporting`);
  expect(reportB.html).toContain(B.name);
  expect(reportB.html).toContain(`Suma netă cuvenită pentru lună: ${mdl(B.statement!.current_net)}`);

  for (const value of [B.name, B.film!.title, mdl(B.statement!.current_net), m.buyer!.name, m.buyer!.email]) {
    expect(reportA.html, `A's report mentions "${value}"`).not.toContain(value);
  }
  for (const value of [A.name, A.film!.title, mdl(A.statement!.current_net), m.buyer!.name, m.buyer!.email]) {
    expect(reportB.html, `B's report mentions "${value}"`).not.toContain(value);
  }

  // Without --force a second run sends nothing new for the same month.
  const before = await mailbox.mark();
  artisan(['reporting:send-monthly-reports', m.month]);
  expect(await mailbox.find({ to: A.email!, after: before, subject })).toHaveLength(0);
  expect(await mailbox.find({ to: B.email!, after: before, subject })).toHaveLength(0);
});
