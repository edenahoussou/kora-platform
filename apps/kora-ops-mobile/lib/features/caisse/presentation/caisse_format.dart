/// Formats de la caisse : montants en XOF avec séparateur de milliers,
/// dates et heures locales.
String caisseMoney(int amount, [String currency = 'XOF']) {
  final String digits = amount.abs().toString();
  final StringBuffer out = StringBuffer(amount < 0 ? '-' : '');
  for (int i = 0; i < digits.length; i++) {
    if (i > 0 && (digits.length - i) % 3 == 0) out.write('\u00A0');
    out.write(digits[i]);
  }

  // Espaces insécables : un montant ne se coupe jamais en fin de ligne.
  return '$out\u00A0$currency';
}

/// `+500 XOF` / `-1 000 XOF` : l'écart avec son signe.
String caisseSignedMoney(int amount) =>
    amount > 0 ? '+${caisseMoney(amount)}' : caisseMoney(amount);

String _two(int v) => v.toString().padLeft(2, '0');

String caisseTime(DateTime at) => '${_two(at.hour)}:${_two(at.minute)}';

String caisseDateTime(DateTime at) =>
    '${_two(at.day)}/${_two(at.month)}/${at.year} à ${caisseTime(at)}';
