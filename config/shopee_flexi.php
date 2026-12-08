<?php

/**
 * Shopee FLEXI export invoice prefixes (Jubelio queue / resi scan / pre-create).
 * Domestic Indonesia Shopee remains SP unless overridden on shopee_syncs.
 */
return [
    'flexi_prefixes' => [
        'SPMY' => 'Malaysia',
        'SPSG' => 'Singapore',
        'SPTH' => 'Thailand',
        'SPPH' => 'Philippines',
    ],

    /** Affiliate checkout currency for export shops (invoice prefix → ISO code). */
    'flexi_affiliate_currencies' => [
        'SPMY' => 'MYR',
        'SPSG' => 'SGD',
        'SPTH' => 'THB',
        'SPPH' => 'PHP',
    ],

    'domestic_prefix' => 'SP',
];