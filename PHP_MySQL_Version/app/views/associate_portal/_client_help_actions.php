<?php
// D-463 / D-467: the buttons on an invitation or request row — used in "Waiting for the buyer" and in "Links and requests".
use App\Helpers\Csrf;
use App\Repositories\AssociateInvitationRepository;
?>
<?php if (AssociateInvitationRepository::isUsable($i) && $i['kind'] === 'client_link'): // D-486 (owner 4 Dec 2026): he can copy his link again until it expires ?><button type="button" class="btn-sm btn-secondary" data-copy="<?= htmlspecialchars(rtrim((string) \App\Config\Env::get('APP_URL', ''), '/') . '/invite/' . (string) $i['token']) ?>" data-copy-link>Copy link</button> <form method="post" action="/associate/invitations/<?= (int) $i['id'] ?>/cancel" data-confirm="Cancel this link?" class="inline-form"><?= Csrf::field() ?><button type="submit" class="btn-sm btn-secondary">Cancel link</button></form><?php endif; ?>
<?php if (in_array('resend', $__st['actions'], true)): ?><form method="post" action="/associate/invitations/<?= (int) $i['id'] ?>/resend-confirmation" class="inline-form"><?= Csrf::field() ?><button type="submit" class="btn-sm btn-secondary">Resend confirmation e-mail</button></form><?php endif; ?>
<?php if (in_array('new_link', $__st['actions'], true)): ?><form method="post" action="/associate/invitations/<?= (int) $i['id'] ?>/new-link" class="inline-form"><?= Csrf::field() ?><button type="submit" class="btn-sm btn-secondary">Send a new link</button></form><?php endif; ?>
<?php if (in_array('email', $__st['actions'], true)): ?><details><summary class="small">Correct the buyer's e-mail</summary>
  <form method="post" action="/associate/invitations/<?= (int) $i['id'] ?>/buyer-email" class="inline-form"><?= Csrf::field() ?>
    <input type="email" name="email" required maxlength="190" placeholder="e.g. purchase@buyer-company.com" aria-label="The buyer's correct e-mail">
    <button type="submit" class="btn-sm btn-secondary">Save and send</button></form></details><?php endif; ?>
<details><summary class="small">Ask NexaCrest about this client</summary>
  <form method="post" action="/associate/invitations/<?= (int) $i['id'] ?>/ask"><?= Csrf::field() ?>
    <select name="reason" required aria-label="What you need"><option value="">Choose…</option><?php foreach (\App\Services\AssociateClientHelp::ASK_REASONS as $__rk => $__rl): ?><option value="<?= $__rk ?>"><?= htmlspecialchars($__rl) ?></option><?php endforeach; ?></select>
    <textarea name="note" maxlength="1000" rows="3" placeholder="Optional — the buyer's e-mail, WhatsApp or phone so we can reach the buyer, and any other details (e.g. buyer@email.com · +00 0000000000 · they did not get our e-mail)" aria-label="Your note to NexaCrest (optional)"></textarea>
    <button type="submit" class="btn-sm">Send to NexaCrest</button></form></details>
