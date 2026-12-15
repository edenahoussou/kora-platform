import '../../domain/entities/counter_sale.dart';

/// Formats de « Mes ventes » : dates en français, statuts lisibles.
/// Sans thème, utilisables des deux côtés (maison et design system).
const List<String> _months = <String>[
  'janv.',
  'févr.',
  'mars',
  'avr.',
  'mai',
  'juin',
  'juil.',
  'août',
  'sept.',
  'oct.',
  'nov.',
  'déc.',
];

String _two(int v) => v.toString().padLeft(2, '0');

/// « 14 déc. ».
String ventesDayMonth(DateTime d) => '${d.day} ${_months[d.month - 1]}';

/// « 08:20 ».
String ventesTime(DateTime d) => '${_two(d.hour)}:${_two(d.minute)}';

/// « à 08:20 » aujourd'hui, « hier à 18:05 », sinon « le 12 déc. à 09:10 ».
String ventesWhen(DateTime d, {DateTime? now}) {
  final DateTime today = now ?? DateTime.now();
  final DateTime day = DateTime(d.year, d.month, d.day);
  final int days = DateTime(
    today.year,
    today.month,
    today.day,
  ).difference(day).inDays;

  return switch (days) {
    0 => 'à ${ventesTime(d)}',
    1 => 'hier à ${ventesTime(d)}',
    _ => 'le ${ventesDayMonth(d)} à ${ventesTime(d)}',
  };
}

String ventesStatusLabel(CounterSaleStatus status) => switch (status) {
  CounterSaleStatus.awaitingPayment => 'En attente de paiement',
  CounterSaleStatus.paid => 'Payée',
  CounterSaleStatus.boarded => 'Embarqué',
  CounterSaleStatus.cancelled => 'Annulée',
  CounterSaleStatus.expired => 'Expirée',
};
