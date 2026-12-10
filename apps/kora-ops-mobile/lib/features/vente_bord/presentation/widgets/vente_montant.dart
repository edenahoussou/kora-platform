/// Met en forme un montant tel que le serveur l'a renvoyé.
///
/// Les montants KORA circulent en entier, dans la plus petite unité de la
/// devise — le XOF n'a pas de centimes. On groupe les milliers pour
/// qu'un convoyeur lise « 12 500 » et non « 12500 » : à bord, une erreur
/// de lecture d'un facteur dix se règle en espèces.
String formatMontant(int amount, String currency) {
  final String digits = amount.abs().toString();
  final StringBuffer grouped = StringBuffer();

  for (int i = 0; i < digits.length; i++) {
    if (i > 0 && (digits.length - i) % 3 == 0) grouped.write(' ');
    grouped.write(digits[i]);
  }

  final String sign = amount < 0 ? '-' : '';

  return '$sign$grouped $currency';
}
