import 'dart:async';
import 'dart:convert';
import 'dart:typed_data';

import 'package:shared_preferences/shared_preferences.dart';

import '../../../core/errors/failures.dart';
import '../../../core/result/result.dart';
import '../../vente_guichet/domain/entities/guichet_sale_outcome.dart';
import '../../vente_guichet/domain/repositories/guichet_sale_repository.dart';
import '../domain/entities/counter_sale.dart';

/// Les ventes guichet du convoyeur connecté.
///
/// Le serveur ne publie pas encore de liste « ventes de l'agent » (voir
/// `docs/api/plan-api-caisse-guichet-convoyeur.md`) : chaque vente faite
/// sur ce téléphone est notée dans un journal local, **un par agent**, et
/// son statut est relu sur la route existante `GET bookings/{uuid}`. Les
/// billets se relisent sur `GET bookings/{uuid}/tickets`.
class MesVentesRepository {
  MesVentesRepository({
    required SharedPreferences preferences,
    required GuichetSaleRepository guichet,
    required String? Function() currentUser,
    DateTime Function()? now,
  }) : _preferences = preferences,
       _guichet = guichet,
       _currentUser = currentUser,
       _now = now ?? DateTime.now;

  final SharedPreferences _preferences;
  final GuichetSaleRepository _guichet;
  final String? Function() _currentUser;
  final DateTime Function() _now;

  /// Les ventes au-delà sont oubliées (les plus anciennes d'abord).
  static const int maxEntries = 300;

  /// Statuts relus à chaque ouverture : les plus récents encore ouverts.
  static const int maxRefresh = 30;

  final StreamController<void> _changes = StreamController<void>.broadcast();

  /// Une vente notée ou mise à jour : l'accueil se relit.
  Stream<void> get changes => _changes.stream;

  String? get _key {
    final String? user = _currentUser();
    return user == null ? null : 'mes_ventes.v1.$user';
  }

  /// Les ventes de l'agent connecté, la plus récente d'abord.
  List<CounterSale> sales() {
    final String? key = _key;
    if (key == null) return const <CounterSale>[];
    final String? raw = _preferences.getString(key);
    if (raw == null || raw.isEmpty) return const <CounterSale>[];

    try {
      final Object? decoded = jsonDecode(raw);
      if (decoded is! List) return const <CounterSale>[];

      return <CounterSale>[
        for (final Object? item in decoded)
          if (item is Map<String, dynamic>) CounterSale.fromJson(item),
      ]..sort((CounterSale a, CounterSale b) => b.soldAt.compareTo(a.soldAt));
    } on FormatException {
      return const <CounterSale>[];
    }
  }

  /// Bilan du jour : ventes payées et montant encaissé.
  CounterSalesSummary today() {
    final DateTime now = _now();
    return CounterSalesSummary.of(
      sales().where(
        (CounterSale s) =>
            s.soldAt.year == now.year &&
            s.soldAt.month == now.month &&
            s.soldAt.day == now.day,
      ),
    );
  }

  /// Note une vente (places réservées) ou la met à jour (payée).
  Future<void> record(CounterSale sale) async {
    final String? key = _key;
    if (key == null) return;

    final List<CounterSale> all = <CounterSale>[
      sale,
      for (final CounterSale s in sales())
        if (s.reservationUuid != sale.reservationUuid) s,
    ];
    await _save(key, all.take(maxEntries).toList());
    _changes.add(null);
  }

  /// Relit sur le serveur le statut des ventes encore ouvertes. Une vente
  /// que le serveur ne peut pas relire garde son dernier statut connu.
  /// Renvoie `false` si aucune n'a pu être relue (hors ligne).
  Future<bool> refreshStatuses() async {
    final String? key = _key;
    if (key == null) return true;
    final List<CounterSale> current = sales();
    final List<CounterSale> open = current
        .where((CounterSale s) => !s.status.isFinal)
        .take(maxRefresh)
        .toList();
    if (open.isEmpty) return true;

    final List<Result<String?>> results = await Future.wait(
      open.map(
        (CounterSale s) => _guichet.reservationStatus(s.reservationUuid),
      ),
    );

    final Map<String, CounterSaleStatus> updated =
        <String, CounterSaleStatus>{};
    bool reached = false;
    for (int i = 0; i < open.length; i++) {
      results[i].when(
        onSuccess: (String? status) {
          reached = true;
          final CounterSaleStatus? value = CounterSaleStatus.fromReservation(
            status,
          );
          if (value != null && value != open[i].status) {
            updated[open[i].reservationUuid] = value;
          }
        },
        onFailure: (Failure _) {},
      );
    }

    // Un autre agent a pu se connecter pendant la relecture.
    if (updated.isNotEmpty && _key == key) {
      await _save(key, <CounterSale>[
        for (final CounterSale s in current)
          updated.containsKey(s.reservationUuid)
              ? s.copyWith(status: updated[s.reservationUuid])
              : s,
      ]);
      _changes.add(null);
    }

    return reached;
  }

  /// Les billets d'une vente payée. Leurs codes sont notés sur la vente,
  /// pour que la recherche de « Mes ventes » les retrouve.
  Future<Result<List<GuichetTicket>>> tickets(String reservationUuid) async {
    final Result<List<GuichetTicket>> result = await _guichet.tickets(
      reservationUuid,
    );
    final List<GuichetTicket>? tickets = result.when(
      onSuccess: (List<GuichetTicket> value) => value,
      onFailure: (Failure _) => null,
    );
    if (tickets != null && tickets.isNotEmpty) {
      await _noteTicketCodes(reservationUuid, <String>[
        for (final GuichetTicket t in tickets)
          if (t.shortCode.isNotEmpty) t.shortCode,
      ]);
    }

    return result;
  }

  /// Le PDF d'un billet, pour le partager, l'enregistrer ou l'imprimer.
  Future<Result<Uint8List>> ticketPdf(String ticketUuid) =>
      _guichet.ticketPdf(ticketUuid);

  Future<void> _noteTicketCodes(
    String reservationUuid,
    List<String> codes,
  ) async {
    final String? key = _key;
    if (key == null || codes.isEmpty) return;

    bool changed = false;
    final List<CounterSale> updated = <CounterSale>[];
    for (final CounterSale s in sales()) {
      if (s.reservationUuid == reservationUuid &&
          s.ticketCodes.join('|') != codes.join('|')) {
        changed = true;
        updated.add(s.copyWith(ticketCodes: codes));
      } else {
        updated.add(s);
      }
    }
    if (!changed) return;
    await _save(key, updated);
    _changes.add(null);
  }

  Future<void> _save(String key, List<CounterSale> sales) =>
      _preferences.setString(
        key,
        jsonEncode(<Map<String, dynamic>>[
          for (final CounterSale s in sales) s.toJson(),
        ]),
      );
}
