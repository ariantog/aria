<?php

/**
 * Seed source for Kurir / shipping_agent mapping (installed into DB on first migration).
 *
 * Runtime reads `omnichannel_courier_mappings` via OmnichannelCourierMapping — maintain
 * couriers in Omnichannel → Settings → Kurir mapping, not by editing this file on prod.
 *
 * Each `kurir[]` entry (copied by OmnichannelCourierMappingSeeder when the table is empty):
 * - `key`       Stable slug (ops / code reference), e.g. jne_express
 * - `label`     Display label stored on new writes and shown in the Kurir filter
 * - `aliases`   Raw strings from Shopee/TikTok/Tokopedia payloads or legacy DB rows
 * - `in_filter` When true (default), label appears in the Current orders Kurir dropdown
 *
 * Filter SQL expands the selected label to whereIn(all aliases + label) for that key.
 */
return [

    'kurir' => [
        [
            'key' => 'spx',
            'label' => 'SPX',
            'aliases' => [],
        ],
        [
            'key' => 'spx_express',
            'label' => 'SPX Express',
            'aliases' => [],
        ],
        [
            'key' => 'spx_instant_sameday',
            'label' => 'SPX Instant / Sameday',
            'aliases' => ['SPX Instant/Sameday', 'SPX Sameday', 'SPX Instant'],
        ],
        [
            'key' => 'jnt_express',
            'label' => 'J&T Express',
            'aliases' => ['JNT Express'],
        ],
        [
            'key' => 'jnt_cargo',
            'label' => 'J&T Cargo',
            'aliases' => ['JNT Cargo'],
        ],
        [
            'key' => 'jnt_express_hemat',
            'label' => 'J&T Express Hemat',
            'aliases' => ['JNT Hemat', 'J&T Hemat', 'JNT Express Hemat'],
        ],
        [
            'key' => 'jne_reguler',
            'label' => 'JNE Reguler',
            'aliases' => ['JNE Regular'],
        ],
        [
            'key' => 'jne_express',
            'label' => 'JNE Express',
            'aliases' => ['JNE Expres'],
        ],
        [
            'key' => 'jne_yes',
            'label' => 'JNE YES',
            'aliases' => [],
        ],
        [
            'key' => 'jne_cargo',
            'label' => 'JNE Cargo',
            'aliases' => [],
        ],
        [
            'key' => 'jnt_reguler',
            'label' => 'J&T Reguler',
            'aliases' => ['JNT Reguler', 'J&T Regular', 'JNT Regular'],
        ],
        [
            'key' => 'jtr',
            'label' => 'JTR',
            'aliases' => [],
        ],
        [
            'key' => 'idx',
            'label' => 'IDX',
            'aliases' => [],
        ],
        [
            'key' => 'paxel',
            'label' => 'Paxel',
            'aliases' => [],
        ],
        [
            'key' => 'anteraja',
            'label' => 'Anteraja',
            'aliases' => ['AnterAja'],
        ],
        [
            'key' => 'anteraja_reguler',
            'label' => 'Anteraja Reguler',
            'aliases' => ['AnterAja Reguler'],
        ],
        [
            'key' => 'anteraja_economy',
            'label' => 'Anteraja Economy',
            'aliases' => ['AnterAja Economy'],
        ],
        [
            'key' => 'anteraja_sameday',
            'label' => 'Anteraja Sameday',
            'aliases' => ['AnterAja Sameday'],
        ],
        [
            'key' => 'sicepat',
            'label' => 'SiCepat',
            'aliases' => ['Sicepat'],
        ],
        [
            'key' => 'sicepat_reg',
            'label' => 'SiCepat Reg',
            'aliases' => ['Sicepat Reg', 'SiCepat Reguler', 'Sicepat Reguler'],
        ],
        [
            'key' => 'sicepat_ekonomis',
            'label' => 'SiCepat Ekonomis',
            'aliases' => ['Sicepat Ekonomis'],
        ],
        [
            'key' => 'gosend_instant',
            'label' => 'GoSend Instant',
            'aliases' => ['Gosend Instant', 'Go Send Instant'],
        ],
        [
            'key' => 'grabexpress_instant',
            'label' => 'GrabExpress Instant',
            'aliases' => ['Grab Express Instant'],
        ],
        [
            'key' => 'ninja_van',
            'label' => 'Ninja Van',
            'aliases' => ['NinjaVan'],
        ],
        [
            'key' => 'belum_alokasi',
            'label' => 'Reguler (Belum Alokasi)',
            'aliases' => [],
            'in_filter' => true,
        ],
    ],

];