import '../../domain/entities/guichet_catalog.dart';
import '../../domain/entities/guichet_payment.dart';
import '../../domain/entities/guichet_sale_outcome.dart';
import '../../domain/entities/guichet_traveller.dart';
import '../../domain/entities/sale_seat.dart';

/// Lecture des réponses de l'API passager pour la vente guichet.
///
/// Tolérante comme les autres DTO de l'app : une enveloppe `data` ou la
/// racine, et un élément illisible est écarté plutôt que deviné — jamais
/// un départ, un prix ou une place inventés.
abstract final class GuichetSaleDtos {
  /// `GET bus/cities` : une entrée par ville, telle que le serveur la
  /// nomme. La recherche se fait ensuite au nom (`from_city`).
  static List<GuichetCity> cities(Object? body) {
    final List<GuichetCity> cities = <GuichetCity>[
      for (final Object? raw in _list(_data(body)))
        if (_cityOf(_map(raw)) case final GuichetCity city) city,
    ]..sort((GuichetCity a, GuichetCity b) => a.name.compareTo(b.name));

    return cities;
  }

  static GuichetCity? _cityOf(Map<dynamic, dynamic> json) {
    final String? name = _string(json['city']) ?? _string(json['name']);
    if (name == null) return null;
    // Une ville sans aucun arrêt actif ne mène nulle part.
    final int? stops = _int(json['stops_count']);
    if (stops == 0) return null;

    return GuichetCity(
      uuid: name,
      name: name,
      country: (_string(json['country']) ?? 'BJ').toUpperCase(),
    );
  }

  /// `GET bus/itineraries` (aller simple) : les départs **directs**.
  ///
  /// Les correspondances sont écartées : le parcours guichet vend un
  /// départ, un plan de salle, et ne sait pas encore enchaîner deux bus.
  /// `GET bus/itineraries` : un aller simple rend `{data: [...]}`, un
  /// aller-retour `{outbound: [...], inbound: [...]}`. La forme suit
  /// l'intention envoyée (`trip_type`), pas la présence d'une date.
  static GuichetDepartureSearch departureSearch(
    Object? body, {
    required bool roundTrip,
  }) {
    if (!roundTrip) {
      return GuichetDepartureSearch(outbound: departures(body));
    }
    final Map<dynamic, dynamic> map = _map(_data(body));

    return GuichetDepartureSearch(
      outbound: departures(map['outbound']),
      inbound: departures(map['inbound']),
    );
  }

  static List<GuichetDeparture> departures(Object? body) {
    return <GuichetDeparture>[
      for (final Object? raw in _list(_data(body)))
        if (_departureOf(_map(raw)) case final GuichetDeparture departure)
          departure,
    ];
  }

  static GuichetDeparture? _departureOf(Map<dynamic, dynamic> itinerary) {
    final List<dynamic> legs = _list(itinerary['legs']);
    if (legs.length != 1) return null;

    final Map<dynamic, dynamic> leg = _map(legs.first);
    final String? uuid = _string(leg['departure_uuid']);
    final DateTime? departsAt = _dateTime(leg['departure_at']);
    final Map<dynamic, dynamic> origin = _map(leg['origin_stop']);
    final Map<dynamic, dynamic> destination = _map(leg['destination_stop']);
    final String? originStop = _string(origin['uuid']);
    final String? destinationStop = _string(destination['uuid']);
    final int? amount = _int(leg['amount']);
    if (uuid == null ||
        departsAt == null ||
        originStop == null ||
        destinationStop == null ||
        amount == null) {
      return null;
    }

    final Map<dynamic, dynamic> bus = _map(leg['bus']);
    final String originName = _placeName(origin);
    final String destinationName = _placeName(destination);
    // Le billet et le journal affichent le trajet (villes), pas le nom
    // commercial de la ligne (« Nord-Est ») : on garde origine → destination.
    final String originCity = _string(origin['city']) ?? originName;
    final String destinationCity =
        _string(destination['city']) ?? destinationName;

    return GuichetDeparture(
      uuid: uuid,
      lineLabel: '$originCity → $destinationCity',
      comfortLabel: _string(leg['service_class_name']) ?? 'KORA',
      departsAt: departsAt,
      arrivesAt: _dateTime(leg['arrival_at']),
      originName: originName,
      destinationName: destinationName,
      originStopUuid: originStop,
      destinationStopUuid: destinationStop,
      priceAmount: amount,
      currency: _string(itinerary['currency']) ?? 'XOF',
      seatsTotal: _int(bus['seat_count']) ?? 0,
      seatsAvailable: _int(leg['available_seats_count']) ?? 0,
      originCountry: (_string(origin['country']) ?? 'BJ').toUpperCase(),
      destinationCountry: (_string(destination['country']) ?? 'BJ')
          .toUpperCase(),
    );
  }

  /// Le nom d'un arrêt tel qu'on le lit au comptoir : la ville, et l'arrêt
  /// quand il s'en distingue (« Cotonou · Gare de Jonquet »).
  static String _placeName(Map<dynamic, dynamic> stop) {
    final String? city = _string(stop['city']);
    final String? name = _string(stop['name']);
    if (city == null) return name ?? '';
    if (name == null || name == city) return city;

    return '$city · $name';
  }

  /// `GET bus/departures/{uuid}/seats` : le plan, et pour chaque code son
  /// UUID (la réservation désigne les sièges par UUID).
  static ({List<SaleSeat> seats, Map<String, String> uuidByCode}) seats(
    Object? body,
  ) {
    final List<SaleSeat> seats = <SaleSeat>[];
    final Map<String, String> uuidByCode = <String, String>{};
    for (final Object? raw in _list(_data(body))) {
      final Map<dynamic, dynamic> json = _map(raw);
      final String? code = _string(json['code']);
      if (code == null) continue;
      final String? uuid = _string(json['uuid']);
      if (uuid != null) uuidByCode[code] = uuid;

      final RegExpMatch? position = RegExp(
        r'^(\d+)\s*([A-Za-z])$',
      ).firstMatch(code);
      seats.add(
        SaleSeat(
          code: code,
          // Un siège invendable reste fermé, quoi qu'annonce sa
          // disponibilité ; un statut inconnu ne se vend pas.
          available:
              json['sellable'] == true &&
              _string(json['availability_status']) == 'available',
          row: position == null ? null : int.tryParse(position.group(1)!),
          column: position == null
              ? null
              : position.group(2)!.toUpperCase().codeUnitAt(0) - 64,
        ),
      );
    }

    return (seats: seats, uuidByCode: uuidByCode);
  }

  /// `POST bus/itinerary-quotes` : l'UUID du devis à retenir ensuite.
  static String? quoteUuid(Object? body) {
    final Map<dynamic, dynamic> data = _map(_data(body));

    return _string(data['itinerary_quote_uuid']) ?? _string(data['uuid']);
  }

  /// `POST …/sale/hold` et `POST …/sale/{réservation}/passengers` rendent
  /// la même réservation (`ReservationResource`, comme l'app passager).
  static GuichetBooking? booking(Object? body) {
    final Map<dynamic, dynamic> data = _map(_data(body));
    final String? uuid = _string(data['uuid']);
    if (uuid == null) return null;

    final Set<String> codes = <String>{};
    for (final Object? source in <Object?>[
      data['segments'],
      data['passengers'],
    ]) {
      for (final Object? entry in _list(source)) {
        final String? code = _string(_map(entry)['seat_code']);
        if (code != null) codes.add(code);
      }
    }

    return GuichetBooking(
      reservationUuid: uuid,
      reference: referenceOf(uuid),
      totalAmount: _int(data['total_amount']) ?? 0,
      subtotalAmount: _int(data['subtotal_amount']),
      promotionDiscountAmount: _int(data['promotion_discount_amount']) ?? 0,
      currency: _string(data['currency']) ?? 'XOF',
      seatCodes: codes.toList(),
      expiresAt: _dateTime(data['expires_at']),
    );
  }

  /// Référence courte d'une réservation, comme l'affiche OPS Web au
  /// guichet : les 8 premiers caractères de l'UUID, en majuscules.
  static String referenceOf(String uuid) {
    final String compact = uuid.replaceAll('-', '').toUpperCase();

    return compact.length <= 8 ? compact : compact.substring(0, 8);
  }

  /// Un voyageur tel que l'attend `POST bookings/{uuid}/passengers`.
  static Map<String, dynamic> passengerJson(
    GuichetTraveller traveller, {
    required String seatUuid,
  }) {
    return <String, dynamic>{
      'first_name': traveller.firstName,
      'last_name': traveller.lastName,
      'seat_uuid': seatUuid,
      'phone': traveller.phone,
      if (traveller.email != null && traveller.email!.isNotEmpty)
        'email': traveller.email,
      if (traveller.documentType != null)
        'document_type': traveller.documentType!.wire,
      if (traveller.documentNumber != null &&
          traveller.documentNumber!.isNotEmpty)
        'document_number': traveller.documentNumber,
      if (traveller.nationality != null) 'nationality': traveller.nationality,
      if (traveller.birthDate != null)
        'birth_date': _isoDay(traveller.birthDate!),
      'yellow_fever_vaccinated': traveller.yellowFeverVaccinated,
    };
  }

  /// `GET payments/methods` : les prestataires Mobile Money à validation
  /// sur le téléphone du payeur. La carte (page web), le widget KKiaPay et
  /// le Wallet ne se déroulent pas au comptoir : ils sont écartés.
  static List<GuichetPaymentOption> paymentOptions(Object? body) {
    final List<GuichetPaymentOption> options = <GuichetPaymentOption>[];
    for (final Object? rawMethod in _list(_map(_data(body))['methods'])) {
      final Map<dynamic, dynamic> method = _map(rawMethod);
      if (_string(method['code']) != 'mobile_money') continue;
      if (method['enabled'] == false) continue;

      for (final Object? rawProvider in _list(method['providers'])) {
        final Map<dynamic, dynamic> provider = _map(rawProvider);
        final String? code = _string(provider['code']);
        if (code == null || provider['enabled'] == false) continue;
        final String interaction = _string(provider['interaction']) ?? 'push';
        if (!interaction.startsWith('push')) continue;

        final List<String> requires = <String>[
          for (final Object? item in _list(provider['requires']))
            if (_string(item) case final String value) value,
        ];
        final List<GuichetNetwork> networks = <GuichetNetwork>[
          for (final Object? raw in _list(provider['network_options']))
            if (_string(_map(raw)['code']) case final String networkCode)
              GuichetNetwork(
                code: networkCode,
                label: _string(_map(raw)['label']) ?? networkCode,
              ),
        ];
        if (networks.isEmpty) {
          for (final Object? raw in _list(provider['networks'])) {
            if (_string(raw) case final String networkCode) {
              networks.add(
                GuichetNetwork(code: networkCode, label: networkCode),
              );
            }
          }
        }

        options.add(
          GuichetPaymentOption(
            method: 'mobile_money',
            provider: code,
            label: _string(provider['label']) ?? code,
            networks: networks,
            needsPhone: requires.contains('phone'),
            needsNetwork: requires.contains('mobile_money_network'),
            pollingIntervalSeconds: _int(provider['polling_interval_seconds']),
          ),
        );
      }
    }

    return options;
  }

  /// `POST payments/initiate`, `POST payments/{uuid}/verify`.
  static GuichetPayment? payment(Object? body) {
    final Map<dynamic, dynamic> data = _map(_data(body));
    final String? uuid = _string(data['uuid']);
    if (uuid == null) return null;

    final GuichetPaymentStatus status = switch (_string(data['status'])) {
      'confirmed' => GuichetPaymentStatus.confirmed,
      'failed' ||
      'cancelled' ||
      'expired' ||
      'refunded' => GuichetPaymentStatus.failed,
      // Tout le reste est une attente : jamais un succès supposé.
      _ => GuichetPaymentStatus.pending,
    };

    return GuichetPayment(
      uuid: uuid,
      status: status,
      message: _string(_map(data['failure'])['message']),
      pollingIntervalSeconds: _int(data['polling_interval_seconds']),
    );
  }

  /// `POST ops/departures/{départ}/sale/payment` →
  /// `{data: {payment: {uuid, status, …}, tickets, receivable}}`.
  static GuichetPayment? salePayment(Object? body) {
    final Map<dynamic, dynamic> data = _map(_data(body));
    final Object? payment = data['payment'];

    return GuichetSaleDtos.payment(
      payment is Map ? <String, dynamic>{'data': payment} : body,
    );
  }

  /// `GET bookings/{uuid}/tickets` : un billet par voyageur. Le siège est
  /// celui du premier tronçon, le nom celui du voyageur rattaché.
  static List<GuichetTicket> tickets(Object? body) {
    return <GuichetTicket>[
      for (final Object? raw in _list(_data(body)))
        if (_ticketOf(_map(raw)) case final GuichetTicket ticket) ticket,
    ];
  }

  static GuichetTicket? _ticketOf(Map<dynamic, dynamic> json) {
    final String? uuid = _string(json['uuid']);
    if (uuid == null) return null;

    final Map<dynamic, dynamic> passenger = _map(json['passenger']);
    final String name = <String?>[
      _string(passenger['first_name']),
      _string(passenger['last_name']),
    ].whereType<String>().join(' ');
    final List<dynamic> segments = _list(json['segments']);

    return GuichetTicket(
      uuid: uuid,
      shortCode: _string(json['short_code']) ?? '',
      qrCode: _string(json['qr_code']) ?? '',
      passengerName: name,
      seatCode: segments.isEmpty
          ? ''
          : _string(_map(segments.first)['seat_code']) ?? '',
    );
  }

  static String _isoDay(DateTime date) {
    final String month = date.month.toString().padLeft(2, '0');
    final String day = date.day.toString().padLeft(2, '0');

    return '${date.year}-$month-$day';
  }

  static Object? _data(Object? body) =>
      body is Map && body.containsKey('data') ? body['data'] : body;

  static Map<dynamic, dynamic> _map(Object? value) =>
      value is Map ? value : const <dynamic, dynamic>{};

  static List<dynamic> _list(Object? value) =>
      value is List ? value : const <dynamic>[];

  static String? _string(Object? value) {
    if (value == null) return null;
    final String text = value.toString().trim();

    return text.isEmpty ? null : text;
  }

  static int? _int(Object? value) {
    if (value is int) return value;
    if (value is num) return value.round();

    return int.tryParse(value?.toString() ?? '');
  }

  static DateTime? _dateTime(Object? value) {
    final String? text = _string(value);

    return text == null ? null : DateTime.tryParse(text)?.toLocal();
  }
}
