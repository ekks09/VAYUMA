<?php
/** VAYUMA Phase 1 — Farmer verification trust badge.
 *
 * Renders a verification pill next to a farmer's name wherever trust matters:
 * dashboard header, produce listings, marketplace cards, profile.
 *
 * Status values:
 *   verified   — emerald, account verified
 *   pending    — gold,   verification in progress
 *   unverified — muted,  not started
 *
 * Variables (optional):
 *   $trust_status - string, one of the three above (default: 'unverified')
 *   $trust_label  - string, custom label (default auto from status)
 */
$trust_status = $trust_status ?? 'unverified';
$trust_label = $trust_label ?? match ($trust_status) {
    'verified'   => 'Verified',
    'pending'    => 'Verification pending',
    default      => 'Verification not started',
};
?>
<span class="vy-trust-badge vy-trust-<?= htmlspecialchars((string)$trust_status, ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars((string)$trust_label, ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars((string)$trust_label, ENT_QUOTES, 'UTF-8') ?>">
  <span class="vy-trust-badge__dot" aria-hidden="true"></span>
  <?= htmlspecialchars((string)$trust_label, ENT_QUOTES, 'UTF-8') ?>
</span>
