import '../../domain/entities/onboard_fare.dart';
import '../../domain/entities/onboard_sale.dart';
import '../../domain/entities/onboard_seat.dart';
import '../../domain/entities/onboard_segment.dart';

/// Lecture des réponses de `ops/departures/{uuid}/onboard-sale/*`.
///
/// Défensif partout : un champ manquant ou d'un autre type donne une
/// valeur neutre, jamais une exception. Un terminal qui plante en plein
/// trajet parce que le serveur a ajouté un champ est un terminal qui ne
/// vend plus — et le convoyeur, lui, a un voyageur debout devant lui.
///
/// Prudence particulière sur ce qui autorise : [saleWindow] lit
/// `sellable` et `boardable` avec `== true`, donc une valeur absente ou
/// mal typée **ferme** la vente au lieu de l'ouvrir.
abstract final class OnboardSaleDtos {
  /// Un voyageur, tel que l'attend `POST …/onboard-sale/holds`
  /// (`passengers[]`). Mêmes clés que l'app passager.
  ///
  /// Les champs du manifeste ne partent que s'ils sont renseignés : sur une
  /// liaison intérieure ils n'existent pas. Seule la vaccination part
  /// toujours — « non vacciné » est une réponse, pas une absence de
  /// réponse.
  static Map<String, dynamic> passengerJson(OnboardTraveller traveller) {
    return <String, dynamic>{
      if (traveller.seatCode != null) 'seat_code': traveller.seatCode,
      'full_name': traveller.fullName,
      if (traveller.firstName != null) 'first_name': traveller.firstName,
      if (traveller.lastName != null) 'last_name': traveller.lastName,
      'phone': traveller.phone,
      if (traveller.email != null) 'email': traveller.email,
      if (traveller.documentType != null)
        'document_type': traveller.documentType!.wire,
      if (traveller.documentNumber != null)
        'document_number': traveller.documentNumber,
      if (traveller.nationality != null) 'nationality': traveller.nationality,
      if (traveller.birthDate != null)
        // `Y-m-d` : une date seule, sans heure ni fuseau.
        'birth_date': _isoDay(traveller.birthDate!),
      'yellow_fever_vaccinated': traveller.yellowFeverVaccinated,
    };
  }

  static String _isoDay(DateTime date) {
    final String month = date.month.toString().padLeft(2, '0');
    final String day = date.day.toString().padLeft(2, '0');

    return '${date.year}-$month-$day';
  }

  static Map<dynamic, dynamic> _map(Object? value) =>
      value is Map ? value : const <dynamic, dynamic>{};

  static List<dynamic> _list(Object? value) =>
      value is List ? value : const <dynamic>[];

  /// `data` de la réponse, ou la réponse elle-même si elle n'enveloppe
  /// pas (les deux formes existent selon les contrôleurs).
  static Map<dynamic, dynamic> _data(Object? body) {
    final Map<dynamic, dynamic> root = _map(body);
    final Object? data = root['data'];

    return data is Map ? data : root;
  }

  static String? _string(Object? value) {
    if (value is String && value.trim().isNotEmpty) return value;

    return null;
  }

  static int? _int(Object? value) {
    if (value is int) return value;
    if (value is num) return value.toInt();
    if (value is String) return int.tryParse(value);

    return null;
  }

  static DateTime? _dateTime(Object? value) {
    final String? raw = _string(value);
    if (raw == null) return null;

    return DateTime.tryParse(raw)?.toLocal();
  }

  static OnboardSaleWindow saleWindow(Object? body) {
    final Map<dynamic, dynamic> data = _data(body);
    final List<OnboardStop> stops =
        _list(data['stops'])
            .map(_map)
            .map((Map<dynamic, dynamic> row) {
              final String? uuid = _string(row['uuid']);
              if (uuid == null) return null;

              return OnboardStop(
                uuid: uuid,
                name: _string(row['name']) ?? '—',
                order: _int(row['order']) ?? 0,
                // `== true` : un arrêt dont le serveur ne dit rien n'est pas
                // une montée possible.
                boardable: row['boardable'] == true,
                served: row['served'] == true,
                city: _string(row['city']),
              );
            })
            .whereType<OnboardStop>()
            .toList()
          ..sort((OnboardStop a, OnboardStop b) => a.order.compareTo(b.order));

    return OnboardSaleWindow(
      sellable: data['sellable'] == true,
      stops: stops,
      reason: _string(data['reason']),
      currentStopUuid:
          _string(data['currentStopUuid']) ??
          _string(data['current_stop_uuid']),
    );
  }

  static List<OnboardSeat> seats(Object? body) {
    final Map<dynamic, dynamic> data = _data(body);
    final Object? rows = data['seats'] ?? (body is Map ? body['data'] : null);

    return _list(rows)
        .map(_map)
        .map((Map<dynamic, dynamic> row) {
          final String? code = _string(row['code']) ?? _string(row['numero']);
          if (code == null) return null;

          return OnboardSeat(
            code: code,
            // Deux formes acceptées : `available` explicite, ou le couple
            // `sellable` + `availability_status` du contrat voyageur.
            available:
                row['available'] == true ||
                (row['sellable'] == true &&
                    _string(row['availability_status']) == 'available'),
            row: _int(row['row']),
            column: _int(row['column']),
          );
        })
        .whereType<OnboardSeat>()
        .toList();
  }

  static OnboardFare? fare(Object? body) {
    final Map<dynamic, dynamic> data = _data(body);
    final String? uuid = _string(data['uuid']) ?? _string(data['quote_uuid']);
    final int? amount =
        _int(data['amount']) ??
        _int(data['total']) ??
        _int(data['total_amount']);
    final int? totalAmount =
        _int(data['total_amount']) ?? _int(data['totalAmount']);
    if (uuid == null || amount == null) return null;

    return OnboardFare(
      quoteUuid: uuid,
      amount: amount,
      currency: _string(data['currency']) ?? 'XOF',
      expiresAt: _dateTime(data['expiresAt']) ?? _dateTime(data['expires_at']),
      totalAmount: totalAmount,
    );
  }

  static OnboardHold? hold(Object? body) {
    final Map<dynamic, dynamic> data = _data(body);
    final String? uuid =
        _string(data['uuid']) ??
        _string(data['reservation_uuid']) ??
        _string(data['reservationUuid']);
    if (uuid == null) return null;

    return OnboardHold(
      reservationUuid: uuid,
      seatCode:
          _string(data['seat_code']) ??
          _string(data['seatCode']) ??
          _firstSeatCode(data) ??
          '—',
      expiresAt: _dateTime(data['expiresAt']) ?? _dateTime(data['expires_at']),
    );
  }

  /// Le siège retenu peut arriver dans une liste `seats`/`passengers`
  /// plutôt qu'en champ direct, selon la forme du contrat serveur.
  static String? _firstSeatCode(Map<dynamic, dynamic> data) {
    for (final Object? key in <Object?>['seats', 'passengers']) {
      final List<dynamic> rows = _list(data[key]);
      if (rows.isEmpty) continue;
      final Map<dynamic, dynamic> first = _map(rows.first);
      final String? code =
          _string(first['seat_code']) ??
          _string(first['seatCode']) ??
          _string(first['code']);
      if (code != null) return code;
    }

    return null;
  }

  /// Le catalogue de `PaymentManager::catalog()` : des méthodes, dont
  /// certaines portent une liste de fournisseurs. On aplatit en une seule
  /// liste d'options proposables telles quelles.
  static List<OnboardPaymentOption> paymentOptions(Object? body) {
    final Map<dynamic, dynamic> data = _data(body);
    final List<dynamic> methods = _list(data['methods']);
    final List<OnboardPaymentOption> options = <OnboardPaymentOption>[];

    for (final Object? rawMethod in methods) {
      final Map<dynamic, dynamic> method = _map(rawMethod);
      final String? code = _string(method['code']) ?? _string(method['type']);
      if (code == null) continue;
      if (method['enabled'] == false) continue;

      final List<String> requires = _list(
        method['requires'],
      ).map(_string).whereType<String>().toList();
      final List<dynamic> providers = _list(method['providers']);

      if (providers.isEmpty) {
        options.add(
          OnboardPaymentOption(
            code: code,
            label: _string(method['label']) ?? code,
            enabled: method['enabled'] != false,
            requires: requires,
          ),
        );
        continue;
      }

      for (final Object? rawProvider in providers) {
        final Map<dynamic, dynamic> provider = _map(rawProvider);
        if (provider['enabled'] == false) continue;
        final String? providerCode = _string(provider['code']);

        options.add(
          OnboardPaymentOption(
            code: code,
            label:
                _string(provider['label']) ?? _string(method['label']) ?? code,
            enabled: true,
            requires: _list(
              provider['requires'],
            ).map(_string).whereType<String>().toList().ifEmpty(requires),
            provider: providerCode,
          ),
        );
      }
    }

    return options;
  }

  static OnboardSettlement settlement(Object? body) {
    final Map<dynamic, dynamic> data = _data(body);
    final String? status = _string(data['status']);

    return OnboardSettlement(
      // Tout ce qui n'est pas explicitement confirmé ou échoué reste en
      // attente : un statut inconnu ne doit jamais valoir confirmation.
      status: switch (status) {
        'confirmed' ||
        'succeeded' ||
        'success' => OnboardSettlementStatus.confirmed,
        'failed' ||
        'refused' ||
        'cancelled' ||
        'expired' => OnboardSettlementStatus.failed,
        _ => OnboardSettlementStatus.pending,
      },
      paymentUuid: _string(data['uuid']) ?? _string(data['payment_uuid']),
      message: _string(data['message']) ?? _string(data['failure_reason']),
      pollingIntervalSeconds: _int(data['polling_interval_seconds']),
    );
  }

  static List<OnboardTicket> tickets(Object? body) {
    // Deux formes vues côté serveur : `data` est soit la liste
    // elle-même, soit un objet qui porte `tickets`.
    final Object? data = _map(body)['data'];
    final List<dynamic> rows = data is List
        ? data
        : _list(_map(data)['tickets']);

    return rows
        .map(_map)
        .map((Map<dynamic, dynamic> row) {
          final String? uuid = _string(row['uuid']);
          final String? reference =
              _string(row['reference']) ?? _string(row['ticket_reference']);
          if (uuid == null || reference == null) return null;

          final Map<dynamic, dynamic> segment = _map(row['segment']);

          return OnboardTicket(
            uuid: uuid,
            reference: reference,
            seatCode:
                _string(row['seat_code']) ?? _string(row['seatCode']) ?? '—',
            travellerName:
                _string(row['passenger_name']) ??
                _string(_map(row['passenger'])['name']) ??
                '—',
            originName:
                _string(segment['origin']) ??
                _string(row['origin_name']) ??
                '—',
            destinationName:
                _string(segment['destination']) ??
                _string(row['destination_name']) ??
                '—',
            amount: _int(row['amount']) ?? 0,
            currency: _string(row['currency']) ?? 'XOF',
            qrPayload: _string(row['qr_code']) ?? _string(row['qr_payload']),
          );
        })
        .whereType<OnboardTicket>()
        .toList();
  }
}

extension _FallbackList on List<String> {
  /// Les exigences du fournisseur priment ; à défaut, celles de la
  /// méthode qui le porte.
  List<String> ifEmpty(List<String> fallback) => isEmpty ? fallback : this;
}
