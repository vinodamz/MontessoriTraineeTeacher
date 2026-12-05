<?php
/**
 * fees/index.php — Fees module landing page.
 *
 * Quick-access hub for all fee tools:
 *   - Fee Calculator (public link to share with parents)
 *   - Parent Fee Guide (personalised, downloadable PDF)
 *   - Fee Configuration (admin: edit amounts)
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/fees.php';

$user = require_module('fees');

$fs = fee_structure();
$admTotal   = array_sum(array_column($fs['admission'], 'amount'));
$monthlyTotal = $fs['schoolFeeMonthly'] + $fs['monthlyBilling'];

$scheme  = !empty($_SERVER['HTTPS']) ? 'https' : 'http';
$host    = $_SERVER['HTTP_HOST'] ?? '';
$calcUrl = "$scheme://$host/fees_calculator.php";

$pageTitle = 'Fees';
$bodyClass = 'page-fees-hub';
require __DIR__ . '/../includes/header.php';
?>

<div class="fees-hub">
    <div class="fees-hub-heading">
        <div><h1>Fee tools</h1><p>Current rates, parent guides and enrolment tools.</p></div>
        <a class="btn btn-primary" href="/fees_calculator.php" target="_blank" rel="noopener">Open fee calculator <span class="sr-only">(opens in a new tab)</span></a>
    </div>

    <section class="fees-hub-rates" aria-label="Configured fee rates">
        <div><span>Admission components</span><strong><?= e(fee_inr($admTotal)) ?></strong><small>Registration, starter kit and renewal</small></div>
        <div><span>Monthly school fee</span><strong><?= e(fee_inr($monthlyTotal)) ?></strong><small><?= e(fee_inr($fs['schoolFeeMonthly'])) ?> base + <?= e(fee_inr($fs['monthlyBilling'])) ?> billing</small></div>
        <div><span>Weekly rate</span><strong><?= e(fee_inr($fs['weeklyRate'])) ?></strong><small>Configured rate per week</small></div>
        <div><span>Quarterly rate</span><strong><?= e(fee_inr($fs['quarterlyRate'])) ?></strong><small>Configured rate for three months</small></div>
    </section>

    <div class="fees-hub-columns">
        <div class="fees-hub-main">
            <section class="fees-hub-panel" aria-labelledby="fees-current-rates">
                <div class="fees-hub-panel-heading"><h2 id="fees-current-rates">Current rates</h2><?php if ($user['role'] === 'admin'): ?><a href="/fees/config.php">Configure fees</a><?php endif; ?></div>
                <table class="fees-hub-table"><caption class="sr-only">Configured school fees and admission components</caption><thead><tr><th scope="col">Item</th><th scope="col">Amount</th></tr></thead><tbody>
                    <?php foreach ($fs['admission'] as $component): ?><tr><th scope="row"><?= e($component['name']) ?></th><td><?= e(fee_inr($component['amount'])) ?></td></tr><?php endforeach; ?>
                    <tr><th scope="row">School fee <small>Monthly base</small></th><td><?= e(fee_inr($fs['schoolFeeMonthly'])) ?></td></tr>
                    <tr><th scope="row">Billing charge <small>Monthly</small></th><td><?= e(fee_inr($fs['monthlyBilling'])) ?></td></tr>
                    <tr><th scope="row">Weekly rate <small>Four-week flat basis</small></th><td><?= e(fee_inr($fs['weeklyRate'])) ?></td></tr>
                    <tr><th scope="row">Quarterly rate <small>Three months</small></th><td><?= e(fee_inr($fs['quarterlyRate'])) ?></td></tr>
                    <tr><th scope="row">UKG readiness <small>Monthly add-on for UKG</small></th><td><?= e(fee_inr($fs['ukgReadiness'])) ?></td></tr>
                    <?php if ((int)$fs['daycareMonthly'] > 0): ?><tr><th scope="row">Daycare <small>Monthly</small></th><td><?= e(fee_inr($fs['daycareMonthly'])) ?></td></tr><?php endif; ?>
                </tbody></table>
                <p class="fees-hub-note">Use the calculator for the full breakdown by grade, payment frequency and care plan.</p>
            </section>

            <section class="fees-hub-panel" aria-labelledby="fees-care-heading">
                <div class="fees-hub-panel-heading"><h2 id="fees-care-heading">Care plan add-ons</h2><span>Per month</span></div>
                <table class="fees-hub-table"><caption class="sr-only">Care plans with a monthly add-on charge</caption><thead><tr><th scope="col">Care plan</th><th scope="col">Monthly add-on</th></tr></thead><tbody>
                    <?php $hasPaidCarePlans = false; foreach ($fs['carePlans'] as $code => $carePlan): if ($carePlan['monthly'] === 0) continue; $hasPaidCarePlans = true; ?><tr><th scope="row"><?= e($carePlan['label']) ?></th><td><?= e(fee_inr($carePlan['monthly'])) ?></td></tr><?php endforeach; ?>
                    <?php if (!$hasPaidCarePlans): ?><tr><td colspan="2">No paid care add-ons configured.</td></tr><?php endif; ?>
                </tbody></table>
                <div class="fees-hub-payment-terms"><h3>Payment terms</h3><p>Payment is due before day <?= (int)$fs['paymentDueDay'] ?> of each month.</p><p><?= (int)$fs['graceDays'] ?> days’ grace · <?= e(fee_inr($fs['lateFee'])) ?> late fee</p></div>
            </section>
        </div>

        <aside class="fees-hub-side" aria-label="Fee guides and tools">
            <section class="fees-hub-panel fees-calculator-link" aria-labelledby="fees-calculator-link-heading">
                <h2 id="fees-calculator-link-heading">Parent calculator link</h2><p>Parents can choose a grade, payment frequency and care plan. No school login is needed.</p>
                <label for="feesCalculatorUrl">Public calculator URL</label><input id="feesCalculatorUrl" type="url" readonly value="<?= e($calcUrl) ?>" aria-describedby="feesCalculatorCopyStatus" spellcheck="false">
                <button class="btn" type="button" data-fees-copy hidden>Copy link</button><p id="feesCalculatorCopyStatus" class="fees-hub-copy-status" role="status" aria-live="polite">Select the link to copy it manually.</p>
            </section>
            <section class="fees-hub-panel fees-hub-tools" aria-labelledby="fees-tools-heading">
                <h2 id="fees-tools-heading">Guides and enrolment</h2>
                <a href="/fees/guide.php"><span><strong>Parent Fee Guide</strong><small>Create a personalised payment schedule and downloadable PDF.</small></span><span aria-hidden="true">›</span></a>
                <a href="/fees/cofee_enroll.php"><span><strong>CoFee Enrollment Wizard</strong><small>Choose the right groups, amounts and dates for a child.</small></span><span aria-hidden="true">›</span></a>
                <a href="/fees/cofee_admin_guide.php"><span><strong>CoFee Admin Guide</strong><small>Steps for groups, members, care add-ons and plan changes.</small></span><span aria-hidden="true">›</span></a>
                <?php if ($user['role'] === 'admin'): ?><a href="/fees/config.php"><span><strong>Fee Configuration</strong><small>Edit the rates and payment terms used by these tools.</small></span><span aria-hidden="true">›</span></a><?php endif; ?>
            </section>
        </aside>
    </div>
</div>
<script>
(() => {
    const field = document.getElementById('feesCalculatorUrl');
    const button = document.querySelector('[data-fees-copy]');
    const status = document.getElementById('feesCalculatorCopyStatus');
    if (!field || !button || !status) return;
    const selectLink = () => {
        field.focus();
        field.select();
        field.setSelectionRange(0, field.value.length);
        status.textContent = 'Link selected. Copy it using your device’s copy command.';
    };
    const canCopy = Boolean(navigator.clipboard && typeof navigator.clipboard.writeText === 'function');
    button.textContent = canCopy ? 'Copy link' : 'Select link';
    button.hidden = false;
    button.addEventListener('click', async () => {
        if (!canCopy) { selectLink(); return; }
        try {
            await navigator.clipboard.writeText(field.value);
            status.textContent = 'Calculator link copied.';
        } catch (error) {
            selectLink();
        }
    });
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
