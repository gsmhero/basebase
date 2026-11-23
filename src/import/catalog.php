<?php
declare(strict_types=1);

/**
 * Basebase product import catalog: which target fields exist and how marketplace column headers
 * (OZON, Wildberries, Yandex Market, generic English/Russian shops) map to them.
 * Rules are regexes tested against ImportKit::norm($header) (lower case, no units, no stars).
 * Order inside 'rules' is the priority when several columns match a unique field.
 */
return [
    'fields' => [
        'sku' => ['label' => N_('SKU / Article'), 'kind' => 'text', 'unique' => true, 'rules' => [
            '/^(артикул|артикул продавца|артикул поставщика|артикул товара|артикул товара продавца|артикул wb|арт|vendor ?code|vendorcode|supplier ?article|supplierarticle|seller ?sku|sellersku|offer ?id|offerid|article|item ?code|код товара|код поставщика|код)$/u',
            '/^(sku|ску|ид товара|id товара|product ?id|идентификатор товара|id предложения)$/u',
        ]],
        'title' => ['label' => N_('Product name'), 'kind' => 'text', 'unique' => true, 'rules' => [
            '/^(название товара|наименование товара|название|наименование|имя товара|товар|name|title|product ?name|product ?title|item ?name)$/u',
        ]],
        'images' => ['label' => N_('Images'), 'kind' => 'urls', 'unique' => false, 'rules' => [
            '/^(ссылка на главное фото|главное фото|основное фото|главное изображение|основное изображение|main ?image|main ?photo|image ?url|image|photo|picture)$/u',
            '/^(ссылки на дополнительные фото|дополнительные фото|дополнительные изображения|additional ?images?|extra ?images?|gallery)$/u',
            '/^(ссылки? на фото|ссылки? на изображени[яе]|ссылки? на картинк[иу]|фото|изображени[яе]|картинк[аи]|фотографии|медиафайлы|медиа|изображение товара|url картинки|url изображения|pictures?|images?|photos?|img|image ?urls?|picture ?urls?|фото товара|ссылки на фото товара)$/u',
        ]],
        'price' => ['label' => N_('Price'), 'kind' => 'money', 'unique' => true, 'rules' => [
            '/^(цена|цена на сайте|цена товара|цена продажи|розничная цена|цена розничная|цена для покупателя|предельная цена|цена с ндс|цена продавца|price|retail ?price|selling ?price|regular ?price|current ?price|цена после скидки|стоимость)$/u',
        ]],
        'promo' => ['label' => N_('Promo Price'), 'kind' => 'money', 'unique' => true, 'rules' => [
            '/^(акционная цена|цена со скидкой|цена по акции|промо цена|промо|promo|promo ?price|promotional ?price|sale ?price|discount ?price|special ?price|цена для поставщика|закупочная цена|цена закупки|оптовая цена|цена опт|цена оптовая|себестоимость|cost|cost ?price|wholesale ?price|вы получаете|you get)$/u',
        ]],
        'stock' => ['label' => N_('Stock'), 'kind' => 'int', 'unique' => true, 'rules' => [
            '/^(остаток|остатки|остаток на складе|остаток товара|количество на складе|количество в наличии|в наличии|наличие|stock|qty|quantity|stock ?quantity|in ?stock|available)$/u',
            '/^доступно к продаже по схеме (fbs|realfbs)$/u',
            '/^(доступно к продаже|доступно|остаток fbs|остаток fbo)/u',
        ]],
        'category' => ['label' => N_('Category'), 'kind' => 'text', 'unique' => true, 'rules' => [
            '/^(категория|category|категория товара|предмет|раздел)$/u',
        ]],
        'short' => ['label' => N_('Short Description'), 'kind' => 'text', 'unique' => true, 'rules' => [
            '/^(краткое описание|короткое описание|short ?description|summary|подзаголовок|subtitle|anons|анонс)$/u',
        ]],
        'desc' => ['label' => N_('Description'), 'kind' => 'text', 'unique' => true, 'rules' => [
            '/^(описание|описание товара|подробное описание|полное описание|аннотация|description|full ?description|long ?description|annotation|о товаре)$/u',
        ]],
    ],
    // Columns that are marketplace plumbing, not product data: ignored by default (the seller can still map them).
    'skip' => [
        '/^(№|n|#|номер|ошибка|ошибки|недочеты|недочет|предупреждения|предупреждение|error|errors|warnings?)$/u',
        '/(rich|json|хештег|хэштег|hashtag)/u',
        '/^(ндс|размер ндс|vat|рассрочка|ускоренный сбор отзывов|сбор первых отзывов|объединить в похожие товары|название модели|название модели для объединения в одну карточку|артикул фото|образец цвета|количество товара в уеи|минимальное количество оптом|окпд2|тн вэд коды еаэс|нужен код маркировки)$/u',
        '/^(вес в упаковке|ширина упаковки|высота упаковки|длина упаковки|объемный вес|объем товара)$/u',
        '/^(ozon product id|контент-рейтинг|контент рейтинг|метки|отзывы|рейтинг|причины скрытия|дата создания|статус товара|зарезервировано|зарезервировано на моих складах)$/u',
        '/(зачеркнутая цена|цена до скидки|старая цена|old ?price|базовая цена|рекомендуемая цена|min ?price|минимальная цена|цена до акции|предельная цена минимальная)/u',
    ],
];
