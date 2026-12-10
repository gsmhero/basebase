<?php
$faq = [
    [N_('What is basebase?'), N_('A multivendor marketplace with dropshipping. Suppliers list products, resellers and bloggers collect them into their own shops, and customers order. The supplier ships; the reseller earns a commission.')],
    [N_('How do I start selling without stock?'), N_('Register as a Reseller / blogger, open the catalog and press “Collect” on any product. Share the product, a set or your shop page. Orders placed through your link bring you a commission.')],
    [N_('How do I become a supplier?'), N_('Register as a Supplier, add your products with price, stock and the commission you pay to resellers. You receive orders in the Orders manager and update statuses as you ship.')],
    [N_('When do I get paid?'), N_('Earnings are credited to your wallet when an order item is marked as Delivered. Request a payout from Profile & wallet.')],
    [N_('What are sets and groups?'), N_('A set bundles several collected products at a special price with its own link. Groups are labels that let you share a themed part of your showcase.')],
    [N_('Which payout types are supported?'), N_('Self-employed, individual entrepreneur (ИП) and company. Fill in your details in Profile → Personal data.')],
    [N_('How are orders delivered?'), N_('Suppliers choose the carrier (for example CDEK or OZON Shipping). You can track every status from Pending to Delivered in your cabinet.')],
];
// the standard questions above, then the ones the administrator added (Site pages → FAQ)
$own = content_items('faq');
$isAdmin = (me()['role'] ?? '') === 'admin';
layout(t('FAQ'), function () use ($faq, $own, $isAdmin) { ?>
<div class="wrap" style="max-width:820px">
  <div class="page-h"><div class="crumbs"><a href="/"><?= t('Home') ?></a> / <?= t('FAQ') ?></div><h1><?= t('Frequently asked questions') ?></h1></div>
  <?php if ($isAdmin): ?><p><a class="btn sm" href="/admin/content/faq"><?= ico('edit', 16) ?> <?= t('Edit') ?></a></p><?php endif; ?>
  <div class="faq" style="margin-top:24px"><?php foreach ($faq as $i => [$qq, $a]): ?><details <?= $i === 0 ? 'open' : '' ?>><summary><?= e(t($qq)) ?></summary><p><?= e(t($a)) ?></p></details><?php endforeach; ?><?php foreach ($own as $o): ?><details><summary><?= e(content_text($o, 'title')) ?></summary><div class="rich"><?= content_html(content_text($o, 'body')) ?></div></details><?php endforeach; ?></div>
  <p class="muted"><?= t('Still have a question? Create an account and write to us in the Messenger.') ?></p>
</div>
<?php });
