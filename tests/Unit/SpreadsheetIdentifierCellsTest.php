<?php

use App\Support\SpreadsheetIdentifierCells;

it('wraps long digit-only identifiers for excel csv safety', function () {
    expect(SpreadsheetIdentifierCells::csvExcelSafeIdentifier('587133063629734950'))
        ->toBe('="587133063629734950"')
        ->and(SpreadsheetIdentifierCells::csvExcelSafeIdentifier('TT-587133063629734950'))
        ->toBe('TT-587133063629734950');
});