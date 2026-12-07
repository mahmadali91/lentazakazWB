<?php
/**
 * Соответствие начислений Ozon статьям финансовой таблицы.
 *
 * Ozon присылает тип начисления кодом (fin_accrual_types.name, например «Logistic», «LastMile»,
 * «Placements») и русским описанием. Правила проверяются сверху вниз по названию и описанию;
 * первое совпадение задаёт статью. Неизвестные начисления попадают в «Прочие начисления»
 * и видны отдельной строкой в детализации — правило можно добавить здесь.
 *
 * Статьи (см. src/Services/Finance.php):
 *   commission         — комиссия за продажу (вознаграждение Ozon)
 *   last_mile          — последняя миля
 *   logistics          — логистика, магистраль, обработка отправления, доставка, кросс-докинг
 *   returns_processing — обработка возвратов, отмен и невыкупов
 *   acquiring          — эквайринг и платёжные услуги
 *   ads                — продвижение и реклама на Ozon
 *   fbo_services       — сборка, хранение, размещение, приёмка, упаковка
 *   utilization        — утилизация товара
 *   compensation       — компенсации, претензии, товарные компенсации
 *   seller_bonus       — бонусы продавца (Premium)
 *   stars              — «Звёздные товары»
 *   points             — баллы за отзывы, скидки и лояльность
 *   other_services     — прочие услуги
 */
return [
    // --- английские коды Ozon (основной случай) ---
    ['/^acquiring$/i', 'acquiring'],
    ['/^lastmile(?!courier|pickuppoint)/i', 'last_mile'],
    ['/lastmilecourier|lastmilepickuppoint/i', 'last_mile'],
    ['/^fulfillment$|^placements$|packingfee|packagecost|supplyinbound|returnstorageinthewarehouse/i', 'fbo_services'],
    ['/^clientreturn$|^cancellation$|^partialreturn$|preparingtoreturn|pickuppointreturnacceptance|^sellerreturns$/i', 'returns_processing'],
    ['/^promotion$|^marketing$|payperclick|internetsiteadvertising|brandshelf|brandpromotion|pushcampaign|leadgeneration|^brandcommission$|premiumcashbackpromotion/i', 'ads'],
    ['/^disposal$/i', 'utilization'],
    ['/^compensation$|claimcommission|itemcompensation|^correctioncommission$/i', 'compensation'],
    ['/pointsforreviews/i', 'points'],
    ['/premiumcashbackindividualpoints|premiummailingcommission/i', 'seller_bonus'],
    ['/^logistic$|backwardshipment|returnflowlogistic|^crossdock$|crossdockpickup|dropoff|drop-off|pickupcourier|^pick-up$|deliverytohandover|courierdelivery|quantprocessing|^replenishment$|sellerreturndelivery/i', 'logistics'],

    // --- русские описания (на случай новых типов) ---
    ['/последн[а-яё]* мил/ui', 'last_mile'],
    ['/эквайринг|платежн|платёжн|эквайр/ui', 'acquiring'],
    ['/продвижен|реклам|маркетинг|трафарет|буст/ui', 'ads'],
    ['/звезд|звёзд|stars/ui', 'stars'],
    ['/балл|лояльност/ui', 'points'],
    ['/утилизац|утилиз/ui', 'utilization'],
    ['/компенсац|декомпенсац|возмещен|претензи/ui', 'compensation'],
    ['/комисси|вознагражден/ui', 'commission'],
    ['/сборк|хранен|размещен|приемк|приёмк|фулфилмент|упаковк/ui', 'fbo_services'],
    ['/возврат|невыкуп|отмен/ui', 'returns_processing'],
    ['/логистик|магистрал|доставк|транспорт|отправлен|кросс-?докинг|перевоз/ui', 'logistics'],
    ['/услуг|партн|проч|производств|маркировк|сертификац|измерен|вывоз/i', 'other_services'],
];
