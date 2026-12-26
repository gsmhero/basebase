<?php
// /faq/ai-prompt: the instructions a software author gives to an AI coder, as a file
if (($seg[1] ?? '') === 'ai-prompt') {
    header('Content-Type: text/markdown; charset=utf-8');
    header('Content-Disposition: attachment; filename="basebase-activation-prompt.md"');
    echo license_ai_prompt(null), "\n";
    exit;
}

$num = fn(float $v): string => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
$pct = platform_pct();
$fee = round(300 * $pct / 100, 2);   // the example: Public Price 1000, Selling Price 700
$vars = ['pct' => $num($pct), 'fee' => $num($fee), 'rest' => $num(300 - $fee), 'total' => $num(1000 - $fee)];

$sections = [
    'basics' => [N_('Basics'), [
        [N_('What is basebase?'), N_('A multivendor marketplace with dropshipping. Suppliers list products, resellers and bloggers collect them into their own shops, and customers order. The supplier ships; the reseller earns a commission.')],
        [N_('How do I start selling without stock?'), N_('Register as a Reseller / blogger, open the catalog and press “Collect” on any product. Share the product, a set or your shop page. Orders placed through your link bring you a commission.')],
        [N_('How do I become a supplier?'), N_('Register as a Supplier and add your products with a Public Price, a Selling Price and stock. You receive orders in the Orders manager and update statuses as you ship.')],
        [N_('What are sets and groups?'), N_('A set bundles several collected products at a special price with its own link. Groups are labels that let you share a themed part of your showcase.')],
        [N_('What else can a shop do?'), N_('Write a blog, talk to buyers in the Messenger (with pictures), put your shop on your own website with an embed code, and hide your public profile when you need a break.')],
        [N_('How are orders delivered?'), N_('Suppliers choose the carrier (for example CDEK or OZON Shipping). You can track every status from Pending to Delivered in your cabinet.')],
    ]],
    'prices' => [N_('Prices and earnings'), [
        [N_('What are the Public Price and the Selling Price?'), N_('The Public Price is what customers pay and see. The Selling Price is what you, the supplier, receive. The difference between them is the Profit.')],
        [N_('How is the Profit shared?'), N_('The platform takes {pct}% of the Profit. If a blogger sold the product, the blogger gets the rest of the Profit. Without a blogger you keep the rest.')],
        [N_('Can you give an example?'), N_('Public Price 1000 ₽, Selling Price 700 ₽: the Profit is 300 ₽ and the platform takes {fee} ₽. Sold through a blogger: you receive 700 ₽ and the blogger {rest} ₽. Sold without a blogger: you receive {total} ₽.')],
        [N_('What are Goodwill and Target Support?'), N_('Sellers whose account is linked with Sysfera can give two more shares of the Profit: Goodwill goes to the seller’s Invest VIP Wallet, Target Support goes to the VIP Wallet of the user the seller supports. Both are taken before the blogger’s share.')],
        [N_('When do I get paid?'), N_('Earnings are credited when an order item is marked as Delivered. They go to your basebase wallet, where you request a payout from Profile & wallet; sellers linked with Sysfera receive them into their Sysfera wallets.')],
        [N_('Which payout types are supported?'), N_('Self-employed, individual entrepreneur (ИП) and company. Fill in your details in Profile → Personal data.')],
    ]],
    'digital' => [N_('Digital products and license keys'), [
        [N_('What are Digital Products?'), N_('Software and other downloads sold with a license key. You add a download link that starts with https:// (basebase does not store your files; only buyers see the link), a Public Price and a Selling Price.')],
        [N_('Where do the keys come from?'), N_('Choose the serial key generator, and basebase creates a new key like BB-7K2M-9QXD-4HTR-W8NP for each sale, or import your own keys, one per line. You also set how many computers one key may be activated on.')],
        [N_('When does the buyer get the key?'), N_('The buyer pays the seller, and the key is released on the order page after the basebase administrator confirms that the money has arrived. A refund or return cancels the key. A test payment gives a test key only.')],
        [N_('Can I sell a subscription?'), N_('Yes: monthly or yearly. The price is for one period. The buyer renews with the same key and loses no days by renewing early; nothing is charged automatically.')],
        [N_('A buyer changed computers. What can I do?'), N_('Open the product in Digital Products and press “Reset computers” next to the key.')],
    ]],
    'dev' => [N_('Software activation for developers'), [
        [N_('How does my program check a key?'), N_('It sends the product ID, the key and a device identifier to the activation address POST /api/v1/license/activate. The answer is a license signed with your product’s private key; the program checks the signature with the public key and can then work offline.')],
        [N_('How do I add activation with an AI coder?'), N_('Download the prompt file below and give it to your AI coder, or open your product in Digital Products and press “Copy instructions for your AI”: that copy already contains your product ID and public key.')],
        [N_('How do I test it?'), N_('On the product page in your cabinet press “Create a test key” (test keys start with TEST-). For a subscription you can also create an expired test key. A release version of your program must refuse test licenses.')],
    ]],
];
// the standard questions above, then the ones the administrator added (Site pages → FAQ)
$own = content_items('faq');
$isAdmin = (me()['role'] ?? '') === 'admin';
layout(t('FAQ'), function () use ($sections, $vars, $own, $isAdmin) { ?>
<div class="wrap" style="max-width:820px">
  <div class="page-h"><div class="crumbs"><a href="/"><?= t('Home') ?></a> / <?= t('FAQ') ?></div><h1><?= t('Frequently asked questions') ?></h1></div>
  <?php if ($isAdmin): ?><p><a class="btn sm" href="/admin/content/faq"><?= ico('edit', 16) ?> <?= t('Edit') ?></a></p><?php endif; ?>
  <p class="row" style="gap:8px"><?php foreach ($sections as $id => [$name]): ?><a class="btn sm" style="flex:none" href="#<?= $id ?>"><?= e(t($name)) ?></a><?php endforeach; ?></p>
  <?php $first = true; foreach ($sections as $id => [$name, $items]): ?>
    <h2 id="<?= $id ?>" style="margin-top:28px"><?= e(t($name)) ?></h2>
    <div class="faq"><?php foreach ($items as [$qq, $a]): ?><details <?= $first ? 'open' : '' ?>><summary><?= e(t($qq)) ?></summary><p><?= e(t($a, $vars)) ?></p></details><?php $first = false; endforeach; ?></div>
    <?php if ($id === 'dev'): ?><p><a class="btn gold" href="/faq/ai-prompt" download><?= ico('code', 16) ?> <?= t('Download the prompt file for your AI') ?></a></p><?php endif; ?>
  <?php endforeach; ?>
  <?php if ($own): ?><h2 style="margin-top:28px"><?= t('More questions') ?></h2>
    <div class="faq"><?php foreach ($own as $o): ?><details><summary><?= e(content_text($o, 'title')) ?></summary><div class="rich"><?= content_html(content_text($o, 'body')) ?></div></details><?php endforeach; ?></div><?php endif; ?>
  <p class="muted"><?= t('Still have a question? Create an account and write to us in the Messenger.') ?></p>
</div>
<?php });
