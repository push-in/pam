<?php
// Formats that need ICU's data, not only the intl extension.
$price = (new NumberFormatter('pt_BR', NumberFormatter::CURRENCY))->formatCurrency(1234.5, 'BRL');
$date = (new IntlDateFormatter('pt_BR', IntlDateFormatter::LONG, IntlDateFormatter::NONE, 'UTC'))->format(0);
echo 'intl error: ', intl_get_error_code(), "\n";
echo 'currency: ', str_replace("\u{a0}", ' ', (string) $price), "\n";
echo 'date: ', $date, "\n";
