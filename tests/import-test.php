<?php
declare(strict_types=1);
/**
 * Product importer tests: spreadsheet reader, header/format detection, column mapping, templates, row planning.
 * Fixtures are generated here with the real marketplace structures (OZON category template with group row /
 * "required" row / help row / hidden service sheets, OZON "Товары" report with a title row, WB-style
 * windows-1251 csv with semicolons, Yandex-style utf-8 csv with BOM, English comma csv). Sample values only.
 * Run:  php tests/import-test.php      (optionally set IMPORT_REAL_DIR to a folder with real exports)
 */
require __DIR__ . '/XlsxWriter.php';
require __DIR__ . '/../src/import/SheetReader.php';
require __DIR__ . '/../src/import/ImportKit.php';
require __DIR__ . '/../src/import/BbImport.php';

$fail = 0; $n = 0;
function ok($cond, string $what): void { global $fail, $n; $n++; if (!$cond) { $fail++; echo "FAIL: $what\n"; } }
function same($a, $b, string $what): void { ok($a === $b, $what . ' (got ' . json_encode($a, JSON_UNESCAPED_UNICODE) . ', expected ' . json_encode($b, JSON_UNESCAPED_UNICODE) . ')'); }

$cat = BbImport::catalog();
$tmp = sys_get_temp_dir() . '/bbimp-' . bin2hex(random_bytes(4)); mkdir($tmp);
function put(string $name, string $data): string { global $tmp; $p = "$tmp/$name"; file_put_contents($p, $data); return $p; }
function choice_of(array $g, array $headers, string $header): string { foreach ($headers as $c => $h) if ($h === $header) return $g[$c]['field']; return '?'; }

/* ---------- number / url helpers ---------- */
same(ImportKit::parseMoney('445,00'), 445.0, 'money 445,00');
same(ImportKit::parseMoney('1 450,50 ₽'), 1450.5, 'money with spaces and ruble sign');
same(ImportKit::parseMoney("1\u{00A0}450"), 1450.0, 'money with nbsp');
same(ImportKit::parseMoney('1,450.50'), 1450.5, 'money en thousands');
same(ImportKit::parseMoney('1.450,50'), 1450.5, 'money ru thousands');
same(ImportKit::parseMoney('199.9'), 199.9, 'money dot');
same(ImportKit::parseMoney('abc'), null, 'money garbage');
same(ImportKit::parseMoney('12 руб.'), 12.0, 'money руб.');
same(ImportKit::parseInt('12,0'), 12, 'int 12,0');
same(ImportKit::splitUrls("https://a.ru/1.jpg\nhttps://a.ru/2.jpg; https://a.ru/3.jpg,https://a.ru/4.jpg"), ['https://a.ru/1.jpg', 'https://a.ru/2.jpg', 'https://a.ru/3.jpg', 'https://a.ru/4.jpg'], 'split urls');
same(ImportKit::norm('Цена на сайте, ₽'), 'цена на сайте', 'norm price header');
same(ImportKit::norm('Артикул*'), 'артикул', 'norm star');
same(ImportKit::norm('Доступно к продаже по схеме FBS, шт.'), 'доступно к продаже по схеме fbs', 'norm fbs');
same(ImportKit::norm("Название модели (для объединения в одну\nкарточку)"), 'название модели', 'norm multi-line');

/* ---------- OZON category template (xlsx) ---------- */
$hdr = ['№', 'Артикул*', 'Название товара', 'Предельная цена, руб.*', 'Зачёркнутая цена, руб.', 'НДС, %*', 'Рассрочка', 'SKU', 'Штрихкод (Серийный номер / EAN)', 'ТН ВЭД коды ЕАЭС*', 'Вес в упаковке, г*',
    'Ссылка на главное фото*', 'Ссылки на дополнительные фото', 'Бренд*', 'Название модели (для объединения в одну карточку)', 'Цвет товара', 'Аннотация', 'Rich-контент JSON', 'Количество, штук', 'Ошибка', 'Недочёты'];
$groups = [2 => "Название\nпояснение", 3 => "Цены\nЗаполняйте только при создании", 10 => "Информация о товаре\nБлок можно не заполнять", 15 => "Характеристики\nБлок"];
$g = array_fill(0, 21, ''); foreach ($groups as $c => $v) $g[$c] = $v;
$req = ['', 'Обязательное поле', '', 'Обязательное поле', '', 'Обязательное поле', '', '', '', 'Обязательное поле', 'Обязательное поле', 'Обязательное поле', '', 'Обязательное поле ϟ  Влияет на продвижение', '', 'Ⓜ️ Множественный выбор', '', '', '', '', ''];
$help = ['', 'Введите артикул товара или его номер в вашей системе. Это значение нужно для сопоставления', 'Ознакомьтесь с Требованиями к названию, чтобы повысить конверсию и качество карточки товара', 'Цена, которую вы устанавливаете вручную. Подробнее по ссылке', 'Цена, которую покупатель видит зачёркнутой', 'Укажите ставку НДС. Если товар не облагается', 'Добавим товару пометку', 'Заполните поле, если хотите скопировать чужой товар', 'Введите штрихкод товара от производителя', 'Выберите одно значение из списка', 'Можем взять дополнительную плату', 'Вы можете загрузить товары в xls-шаблоне и API', 'Вы можете загрузить', 'Среди брендов есть продвигаемые', 'Заполните данное поле любым одинаковым значением', 'Основной или доминирующий цвет товара', 'Описание товара, маркетинговый текст', 'Добавьте расширенное описание', 'Сколько штук', 'Критичная ошибка', 'Устаревшее или незаполненное значение'];
$r1 = [1, 'заправка_540бакк', 'Ароматизатор для автомобиля', 1450, 1550, 'Не облагается', 'Нет', '', 'OZN2039218712', '', 45, "https://cdn1.ozone.ru/s3/multimedia-1-d/7513612717.jpg", "https://cdn1.ozone.ru/s3/multimedia-1-a/7514965342.jpg\nhttps://cdn1.ozone.ru/s3/multimedia-1-x/7514954313.jpg", 'Нет бренда', '019cc322ac6a7945', 'прозрачный', 'Уникальный ароматизатор для автомобиля станет отличным подарком', "{\n \"content\": []\n}", 1, '', ''];
$r2 = [2, 'бакарат', 'Ароматизатор для автомобиля Бакарат', 490, 999, 'Не облагается', 'Нет', '', 'OZN1664023629', '', 45, 'https://cdn1.ozone.ru/s3/multimedia-1-o/7514805148.jpg', '', 'Нет бренда', '019cc322ac6a794b', 'черный', 'Бакара — унисекс композиция', '', 1, '', ''];
$r3 = [3, 'бакарат', 'Дубль артикула', 500, '', 'Не облагается', 'Нет', '', '', '', 45, '', '', 'Нет бренда', '', '', '', '', 1, '', ''];
$r4 = [4, '', 'Без цены', '', '', 'Не облагается', 'Нет', '', '', '', 45, '', '', 'Нет бренда', '', '', '', '', 1, '', ''];
$ozon = XlsxWriter::build([
    ['name' => 'Шаблон', 'rows' => [$g, $hdr, $req, $help, $r1, $r2, $r3, $r4]],
    ['name' => 'configs', 'hidden' => true, 'rows' => [['PRODUCTS_TITLE_ROW_INDEX', 'PRODUCTS_FIRST_DATA_ROW_INDEX'], ['XLS_TEMPLATE_INFO_BASE64', 'Qs9C+0LIifSwiOTcxMzk3OTA5Ijp7IklEIjo5NzEzOTc5']]],
    ['name' => 'Озон.Видео', 'rows' => [[], [], [], [], ['Да', '3301909000 - Прочие масла'], ['3302909000 - Прочие смеси', '3307900008 - Косметические']]],
    ['name' => 'validation', 'hidden' => true, 'rows' => array_map(fn($i) => ['3921190000 - Прочие плиты', "знач $i", 'x', 'y', 'z', 'q'], range(1, 60))],
]);
$sheets = SheetReader::read(put('ozon.xlsx', $ozon), 'ozon.xlsx');
same(count($sheets), 4, 'ozon: four sheets read');
same($sheets[0]['name'], 'Шаблон', 'ozon: sheet name');
same($sheets[1]['hidden'], true, 'ozon: hidden sheet flagged');
same($sheets[0]['rows'][4][1], 'заправка_540бакк', 'ozon: shared string cell');
same($sheets[0]['rows'][4][3], '1450', 'ozon: number cell as string');
same($sheets[0]['rows'][4][12], "https://cdn1.ozone.ru/s3/multimedia-1-a/7514965342.jpg\nhttps://cdn1.ozone.ru/s3/multimedia-1-x/7514954313.jpg", 'ozon: multi-line cell');
$t = ImportKit::detect($sheets, $cat);
same($t['sheet'], 'Шаблон', 'ozon: picks the data sheet, not the big hidden validation sheet');
same($t['header_row'], 1, 'ozon: header on 2nd row (group captions above)');
same(count($t['rows']), 4, 'ozon: required/help rows skipped, 4 product rows');
same(array_key_first($t['rows']), 4, 'ozon: first data row index keeps the sheet position');
same($t['groups'][10], 'Информация о товаре', 'ozon: group caption becomes section');
same($t['groups'][16], 'Характеристики', 'ozon: group carries to the right');
$gs = ImportKit::guess($t['headers'], $cat);
$H = $t['headers'];
same(choice_of($gs, $H, 'Артикул*'), 'sku', 'ozon map: Артикул -> sku');
same(choice_of($gs, $H, 'Название товара'), 'title', 'ozon map: title');
same(choice_of($gs, $H, 'Предельная цена, руб.*'), 'price', 'ozon map: price');
same(choice_of($gs, $H, 'Зачёркнутая цена, руб.'), 'skip', 'ozon map: struck-out price not a Basebase price');
same(choice_of($gs, $H, 'SKU'), 'skip', 'ozon map: Ozon SKU is the runner-up sku and must not clash with Артикул');
same(choice_of($gs, $H, 'Ссылка на главное фото*'), 'images', 'ozon map: main image');
same(choice_of($gs, $H, 'Ссылки на дополнительные фото'), 'images', 'ozon map: extra images');
same(choice_of($gs, $H, 'Аннотация'), 'desc', 'ozon map: annotation -> description');
same(choice_of($gs, $H, 'Rich-контент JSON'), 'skip', 'ozon map: rich json skipped');
same(choice_of($gs, $H, 'Ошибка'), 'skip', 'ozon map: error column skipped');
same(choice_of($gs, $H, 'Название модели (для объединения в одну карточку)'), 'skip', 'ozon map: model name is not the title');
same(choice_of($gs, $H, 'Бренд*'), 'as_is', 'ozon map: brand kept as characteristic');
same(choice_of($gs, $H, 'Цвет товара'), 'as_is', 'ozon map: colour kept as characteristic');
same(choice_of($gs, $H, 'Количество, штук'), 'as_is', 'ozon map: pack quantity is not stock');
$rows = ImportKit::extract($t, $gs, $cat);
same(count($rows), 4, 'ozon: four rows extracted');
same($rows[0]['line'], 5, 'ozon: line number = sheet row');
same($rows[0]['v']['sku'], 'заправка_540бакк', 'ozon: sku');
same($rows[0]['v']['price'], 1450.0, 'ozon: price');
same(count($rows[0]['v']['images']), 3, 'ozon: three image urls merged from two columns');
$names = array_column($rows[0]['attrs'], 'name');
ok(in_array('Бренд', $names, true) && in_array('Цвет товара', $names, true), 'ozon: characteristics extracted with clean names');
$brand = array_values(array_filter($rows[0]['attrs'], fn($a) => $a['name'] === 'Бренд'));
same($brand[0]['section'] ?? null, 'Информация о товаре', 'ozon: characteristic section');
$dupes = BbImport::duplicates($rows);
same($dupes, [7 => 6], 'ozon: duplicate SKU in the file reported against the first row');
$none = fn($x) => null;
$p1 = BbImport::plan($rows[0], null, ['status' => 'active'], $none);
same($p1['action'], 'create', 'plan: new product');
same($p1['d']['title'], 'Ароматизатор для автомобиля', 'plan: title');
same(count($p1['d']['images']), 3, 'plan: images');
$p4 = BbImport::plan($rows[3], null, ['status' => 'active'], $none);
same($p4['action'], 'error', 'plan: row without price is an error');
ok(in_array('Price is missing.', $p4['errors'], true), 'plan: price error text');
$p4b = BbImport::plan($rows[3], ['id' => 5, 'price' => '300.00', 'sku' => null, 'title' => 'Old'], ['status' => 'active'], $none);
same($p4b['action'], 'update', 'plan: row without price may update an existing product');
$existing = ['id' => 9, 'price' => '1450.00', 'sku' => 'заправка_540бакк', 'title' => 'Old title', 'promo_price' => null];
$p5 = BbImport::plan($rows[0], $existing, ['status' => 'active'], $none);
same($p5['action'], 'update', 'plan: same SKU updates (idempotent re-import)');
$merged = BbImport::mergeAttrs([['section' => 'A', 'name' => 'Бренд', 'value' => 'old'], ['section' => 'A', 'name' => 'Свой', 'value' => 'keep']], [['section' => 'A', 'name' => 'бренд', 'value' => 'new'], ['section' => 'B', 'name' => 'Цвет', 'value' => 'x']]);
same(array_column($merged, 'value'), ['new', 'keep', 'x'], 'attrs: merge replaces same name, keeps the rest, adds new');

/* ---------- OZON "Товары" report: title row above the headers, Russian prices ---------- */
$rep = XlsxWriter::build([['name' => 'Товары', 'rows' => [
    ['Отчёт по товарам'],
    ['Артикул', 'Ozon Product ID', 'SKU', 'Штрихкод (Серийный номер / EAN)', 'Название товара', 'Контент-рейтинг', 'Бренд', 'Статус товара', 'Категория', 'Тип', 'Доступно к продаже по схеме FBO, шт.', 'Зарезервировано, шт', 'Доступно к продаже по схеме FBS, шт.', 'Доступно к продаже по схеме realFBS, шт.', 'Цена на сайте, ₽', 'Зачёркнутая цена, ₽', 'Размер НДС, %', 'Ошибки'],
    ['саваш', 1151615042, 1664023777, 'OZN1664023777', 'Ароматизатор для автомобиля Саваш', "'86.5", 'Нет бренда', 'Готов к продаже', 'Автоаксессуары', 'Ароматизатор автомобильный', 1, 0, 7, 0, '445,00', '999,00', '0%', ''],
    ['бакарат', 1151615071, 1664023629, 'OZN1664023629', 'Ароматизатор для автомобиля Бакарат', "'86.5", 'Нет бренда', 'Готов к продаже', 'Автоаксессуары', 'Ароматизатор автомобильный', 0, 0, 0, 0, '1 490,00', '999,00', '0%', 'Изображение: плохое'],
]]]);
$t = ImportKit::detect(SheetReader::read(put('report.xlsx', $rep), 'report.xlsx'), $cat);
same($t['header_row'], 1, 'report: header below the title row');
same(count($t['rows']), 2, 'report: two rows');
same($t['groups'], [], 'report: a single-cell title row is not a group row');
$gs = ImportKit::guess($t['headers'], $cat); $H = $t['headers'];
same([choice_of($gs, $H, 'Артикул'), choice_of($gs, $H, 'SKU'), choice_of($gs, $H, 'Ozon Product ID')], ['sku', 'skip', 'skip'], 'report map: sku columns');
same(choice_of($gs, $H, 'Цена на сайте, ₽'), 'price', 'report map: price');
same(choice_of($gs, $H, 'Доступно к продаже по схеме FBS, шт.'), 'stock', 'report map: FBS stock wins');
same([choice_of($gs, $H, 'Доступно к продаже по схеме FBO, шт.'), choice_of($gs, $H, 'Доступно к продаже по схеме realFBS, шт.')], ['skip', 'skip'], 'report map: other stock columns skipped');
same(choice_of($gs, $H, 'Категория'), 'category', 'report map: category');
same(choice_of($gs, $H, 'Зачёркнутая цена, ₽'), 'skip', 'report map: old price skipped');
$rows = ImportKit::extract($t, $gs, $cat);
same([$rows[0]['v']['price'], $rows[1]['v']['price']], [445.0, 1490.0], 'report: comma decimals and space thousands');
same($rows[0]['v']['stock'], 7, 'report: stock from FBS');
$pl = BbImport::plan($rows[0], null, ['status' => 'draft'], fn($name) => $name === 'Автоаксессуары' ? 12 : null);
same($pl['d']['category'], 12, 'plan: category matched by name');
$pl = BbImport::plan($rows[0], null, ['status' => 'draft'], $none);
ok(count($pl['warnings']) === 1 && str_contains($pl['warnings'][0], 'Автоаксессуары'), 'plan: unknown category is a warning, not an error');

/* ---------- CSV flavours ---------- */
$csvWb = "Артикул продавца;Наименование;Цена;Скидка, %;Остаток;Фото;Описание\r\nA-1;Футболка \"Лето\";1 299,00;10;5;https://img.wb.ru/1.jpg;Хлопок\r\nA-2;Шорты;999;;0;;\r\n";
function to1251(string $s): string { $out = ''; foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) as $ch) { $cp = mb_ord($ch); $out .= $cp < 0x80 ? $ch : ($cp >= 0x410 && $cp <= 0x44F ? chr(0xC0 + $cp - 0x410) : ($cp === 0x401 ? "\xA8" : ($cp === 0x451 ? "\xB8" : '?'))); } return $out; }
if (function_exists('mb_ord')) {
    $sh = SheetReader::read(put('wb.csv', to1251($csvWb)), 'wb.csv');
    same($sh[0]['rows'][0], ['Артикул продавца', 'Наименование', 'Цена', 'Скидка, %', 'Остаток', 'Фото', 'Описание'], 'csv windows-1251 + semicolon: headers');
    same($sh[0]['rows'][1][1], 'Футболка "Лето"', 'csv: quoted field');
} else echo "mbstring missing: windows-1251 fixture skipped\n";
$sh = SheetReader::read(put('wb8.csv', "\xEF\xBB\xBF" . $csvWb), 'wb8.csv');
same($sh[0]['rows'][0][0], 'Артикул продавца', 'csv utf-8 BOM stripped');
$t = ImportKit::detect($sh, $cat); $gs = ImportKit::guess($t['headers'], $cat); $H = $t['headers'];
same([choice_of($gs, $H, 'Артикул продавца'), choice_of($gs, $H, 'Наименование'), choice_of($gs, $H, 'Цена'), choice_of($gs, $H, 'Остаток'), choice_of($gs, $H, 'Фото'), choice_of($gs, $H, 'Описание')], ['sku', 'title', 'price', 'stock', 'images', 'desc'], 'wb csv map');
same(choice_of($gs, $H, 'Скидка, %'), 'as_is', 'wb csv map: unknown column is kept as characteristic');
$rows = ImportKit::extract($t, $gs, $cat);
same($rows[0]['v']['price'], 1299.0, 'wb csv: "1 299,00"');
same($rows[1]['v']['stock'], 0, 'wb csv: stock 0 is a value, not empty');

$yan = "\xEF\xBB\xBFoffer-id,name,price,oldprice,picture,description,barcode\n1001,\"Чайник, 2 л\",\"2 500\",3000,https://img.ya.ru/a.jpg https://img.ya.ru/b.jpg,\"Строка 1\nстрока 2\",4600000000000\n";
$t = ImportKit::detect(SheetReader::read(put('ya.csv', $yan), 'ya.csv'), $cat); $gs = ImportKit::guess($t['headers'], $cat); $H = $t['headers'];
same([choice_of($gs, $H, 'offer-id'), choice_of($gs, $H, 'name'), choice_of($gs, $H, 'price'), choice_of($gs, $H, 'picture'), choice_of($gs, $H, 'oldprice')], ['sku', 'title', 'price', 'images', 'skip'], 'yandex csv map');
$rows = ImportKit::extract($t, $gs, $cat);
same($rows[0]['v']['title'], 'Чайник, 2 л', 'yandex csv: comma inside quotes');
same($rows[0]['v']['price'], 2500.0, 'yandex csv: price');
same(count($rows[0]['v']['images']), 2, 'yandex csv: two urls in one cell');
same($rows[0]['v']['desc'], "Строка 1\nстрока 2", 'yandex csv: multi-line description');

$en = "SKU,Product Name,Retail Price,Sale Price,Qty,Image URL,Short Description\nB-7,Lamp,19.90,9.5,12,https://x.com/l.png,Desk lamp\nB-8,Fan,25,30,3,,\n";
$t = ImportKit::detect(SheetReader::read(put('en.csv', $en), 'en.csv'), $cat); $gs = ImportKit::guess($t['headers'], $cat); $H = $t['headers'];
same([choice_of($gs, $H, 'SKU'), choice_of($gs, $H, 'Product Name'), choice_of($gs, $H, 'Retail Price'), choice_of($gs, $H, 'Sale Price'), choice_of($gs, $H, 'Qty'), choice_of($gs, $H, 'Image URL'), choice_of($gs, $H, 'Short Description')], ['sku', 'title', 'price', 'promo', 'stock', 'images', 'short'], 'english csv map');
$rows = ImportKit::extract($t, $gs, $cat);
$pa = BbImport::plan($rows[0], null, ['status' => 'active'], $none); $pb = BbImport::plan($rows[1], null, ['status' => 'active'], $none);
same($pa['d']['promo'], 9.5, 'plan: promo below price kept');
ok(!isset($pb['d']['promo']) && count($pb['warnings']) === 1, 'plan: promo above price ignored with a note');
$bad = ImportKit::extract(['headers' => ['Name', 'Price'], 'groups' => [], 'rows' => [3 => ['Thing', 'free']]], [['field' => 'title', 'name' => ''], ['field' => 'price', 'name' => '']], $cat);
$pc = BbImport::plan($bad[0], null, ['status' => 'active'], $none);
same($pc['action'], 'error', 'plan: unparsable price is an error');
same($bad[0]['line'], 4, 'plan: error row number');

/* ---------- user choices & templates ---------- */
$hs = ['Артикул*', 'Название товара', 'Цена', 'Цена в акции'];
$ch = ImportKit::cleanChoice($hs, ['sku', 'title', 'price', 'price'], ['', '', '', ''], $cat);
same([$ch[2]['field'], $ch[3]['field']], ['price', 'skip'], 'choice: the same unique target twice -> the later column is skipped');
$ch = ImportKit::cleanChoice($hs, ['evil', 'custom', 'skip', 'as_is'], ['', 'Мой <b>ключ</b>', '', ''], $cat);
same([$ch[0]['field'], $ch[1]['field'], $ch[1]['name']], ['as_is', 'custom', 'Мой <b>ключ</b>'], 'choice: unknown value -> as_is, custom keeps the typed name (escaped on output)');
$ch = ImportKit::cleanChoice($hs, ['custom'], [''], $cat);
same($ch[0]['field'], 'as_is', 'choice: custom without a name -> as_is');
$choice = [['field' => 'sku', 'name' => ''], ['field' => 'title', 'name' => ''], ['field' => 'custom', 'name' => 'Модель'], ['field' => 'skip', 'name' => '']];
$tm = ImportKit::templateMapping($hs, $choice, [0 => 1, 2 => 1]);
same(array_keys($tm), ['артикул', 'цена'], 'template: only ticked columns saved, keyed by normalised header');
$tpl = ['id' => 1, 'name' => 'Моя', 'signature' => ImportKit::signature($hs), 'mapping' => $tm];
same(ImportKit::pickTemplate(array_reverse($hs), [$tpl])['id'], 1, 'template: header order does not matter');
same(ImportKit::pickTemplate(['артикул', 'название товара', 'ЦЕНА', 'цена в акции'], [$tpl])['id'], 1, 'template: case-insensitive');
same(ImportKit::pickTemplate(['Артикул', 'Цена', 'Вес'], [$tpl])['id'], 1, 'template: similar file (all saved headers present) still matches');
same(ImportKit::pickTemplate(['Foo', 'Bar'], [$tpl]), null, 'template: unrelated file does not match');
$applied = ImportKit::applyTemplate(ImportKit::guess($hs, $cat), $hs, $tpl);
same([$applied[0]['field'], $applied[2]['field'], $applied[2]['name']], ['sku', 'custom', 'Модель'], 'template: saved choice overrides the auto-detected one');

/* ---------- robustness ---------- */
foreach (['junk.xlsx' => 'not a zip at all', 'old.xls' => "\xD0\xCF\x11\xE0" . str_repeat("\0", 50)] as $name => $data) {
    try { SheetReader::read(put($name, $data), $name); ok(false, "$name should be rejected"); } catch (RuntimeException $e) { ok(true, ''); }
}
same(ImportKit::detect([['name' => 'x', 'rows' => [['only one']], 'hidden' => false]], $cat), null, 'detect: nothing to import');
try { SheetReader::read(put('cut.xlsx', substr($ozon, 0, (int)(strlen($ozon) / 2))), 'cut.xlsx'); ok(false, 'truncated xlsx should be rejected'); } catch (RuntimeException $e) { ok(true, ''); }
$big = SheetReader::read(put('big.xlsx', XlsxWriter::build([['name' => 'S', 'rows' => array_merge([['Артикул', 'Название', 'Цена']], array_map(fn($i) => ["A$i", "Товар $i", 100 + $i], range(1, 3000)))]])), 'big.xlsx');
same(count($big[0]['rows']), 3001, 'big sheet read');
same(count(ImportKit::detect($big, $cat)['rows']), 3000, 'big sheet detect (the page rejects more than ' . ImportKit::MAX_ROWS . ')');
$e = ImportKit::extract(['headers' => ['Артикул', 'Название', 'Цена'], 'groups' => [], 'rows' => [['A1', 'Товар', '5'], ['', '', ''], ['', '', '']]], ImportKit::guess(['Артикул', 'Название', 'Цена'], $cat), $cat);
same(count($e), 1, 'extract: empty rows ignored');

/* ---------- the real exports, when available ---------- */
$real = getenv('IMPORT_REAL_DIR') ?: (getenv('USERPROFILE') ? getenv('USERPROFILE') . '/Downloads' : '');
$files = $real && is_dir($real) ? array_filter(glob($real . '/*_20.11.2026.xlsx') ?: [], fn($f) => !str_contains(basename($f), '~$')) : [];
foreach ($files as $f) {
    $t = ImportKit::detect(SheetReader::read($f, $f), $cat);
    ok($t !== null && $t['header_row'] === 1 && count($t['rows']) > 0, 'real file parsed: ' . basename($f));
    $gs = ImportKit::guess($t['headers'], $cat);
    $map = array_column($gs, 'field');
    ok(in_array('sku', $map, true) && in_array('title', $map, true) && in_array('price', $map, true), 'real file maps sku/title/price: ' . basename($f));
    foreach (ImportKit::extract($t, $gs, $cat) as $r) { $pl = BbImport::plan($r, null, ['status' => 'active'], $none); ok($pl['action'] !== 'error' || $pl['errors'], 'real row plan ' . basename($f) . ' row ' . $r['line']); }
}
echo $files ? 'Real export files checked: ' . count($files) . "\n" : "Real export files not found: skipped that part.\n";

foreach (glob("$tmp/*") as $x) unlink($x);
rmdir($tmp);
if ($fail) { echo "$fail of $n checks failed\n"; exit(1); }
echo "$n checks. All good\n";
