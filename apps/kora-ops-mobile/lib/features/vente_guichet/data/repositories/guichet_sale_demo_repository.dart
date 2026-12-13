import '../../../../core/result/result.dart';
import '../../domain/entities/guichet_catalog.dart';
import '../../domain/entities/guichet_payment.dart';
import '../../domain/entities/guichet_sale_outcome.dart';
import '../../domain/entities/guichet_traveller.dart';
import '../../domain/entities/sale_seat.dart';
import '../../domain/repositories/guichet_sale_repository.dart';

/// Dépôt de **démonstration** pour la vente guichet, derrière le drapeau
/// `--dart-define=VENTE_GUICHET_DEMO=true` (refusé en production).
///
/// Échafaudage de recette : tant que le
/// backend ne publie pas de routes guichet avec l'auth ops, cet
/// échafaudage laisse dérouler et vérifier le parcours de bout en bout
/// sans parler à un mur. Les données sont fabriquées, cohérentes entre
/// elles, et n'engagent aucune recette réelle.
class GuichetSaleDemoRepository implements GuichetSaleRepository {
  GuichetSaleDemoRepository();

  Future<void> get _delay =>
      Future<void>.delayed(const Duration(milliseconds: 450));

  /// Catalogue de villes desservies, du sud au nord du Bénin plus deux
  /// villes frontalières — de quoi composer un trajet international.
  static const List<GuichetCity> _cities = <GuichetCity>[
    GuichetCity(uuid: 'city-cotonou', name: 'Cotonou'),
    GuichetCity(uuid: 'city-porto-novo', name: 'Porto-Novo'),
    GuichetCity(uuid: 'city-bohicon', name: 'Bohicon'),
    GuichetCity(uuid: 'city-dassa', name: 'Dassa', region: 'Dassa-Zoumè'),
    GuichetCity(uuid: 'city-parakou', name: 'Parakou'),
    GuichetCity(uuid: 'city-djougou', name: 'Djougou'),
    GuichetCity(uuid: 'city-natitingou', name: 'Natitingou'),
    GuichetCity(uuid: 'city-tanguieta', name: 'Tanguiéta'),
    GuichetCity(
      uuid: 'city-malanville',
      name: 'Malanville',
      region: 'frontière',
    ),
    GuichetCity(
      uuid: 'city-niamey',
      name: 'Niamey',
      region: 'Niger',
      country: 'NE',
    ),
    GuichetCity(uuid: 'city-lome', name: 'Lomé', region: 'Togo', country: 'TG'),
  ];

  @override
  Future<Result<List<GuichetCity>>> cities() async {
    await _delay;

    return const Result<List<GuichetCity>>.success(_cities);
  }

  @override
  Future<Result<GuichetDepartureSearch>> searchDepartures(
    GuichetSearchCriteria criteria, {
    int passengers = 1,
  }) async {
    await _delay;

    final GuichetCity? origin = criteria.origin;
    final GuichetCity? destination = criteria.destination;
    final DateTime? date = criteria.date;
    if (origin == null || destination == null || date == null) {
      return const Result<GuichetDepartureSearch>.success(
        GuichetDepartureSearch(outbound: <GuichetDeparture>[]),
      );
    }
    final DateTime? returnDate = criteria.returnDate;

    return Result<GuichetDepartureSearch>.success(
      GuichetDepartureSearch(
        outbound: _day(origin, destination, date),
        inbound: criteria.roundTrip && returnDate != null
            ? _day(destination, origin, returnDate)
            : const <GuichetDeparture>[],
      ),
    );
  }

  List<GuichetDeparture> _day(
    GuichetCity origin,
    GuichetCity destination,
    DateTime date,
  ) {
    // Trois départs par jour (06:30, 13:00, 16:00), gammes et prix
    // variés, pour que la liste ressemble à celle de l'app passager.
    const List<({int hour, int minute, String comfort, int price, int free})>
    grid = <({int hour, int minute, String comfort, int price, int free})>[
      (hour: 6, minute: 30, comfort: 'KORA Classique', price: 6000, free: 21),
      (hour: 13, minute: 0, comfort: 'KORA Confort', price: 8500, free: 7),
      (hour: 16, minute: 0, comfort: 'KORA VIP', price: 12000, free: 0),
    ];

    final List<GuichetDeparture> departures = <GuichetDeparture>[
      for (int i = 0; i < grid.length; i++)
        () {
          final ({int hour, int minute, String comfort, int price, int free})
          g = grid[i];
          final DateTime departsAt = DateTime(
            date.year,
            date.month,
            date.day,
            g.hour,
            g.minute,
          );

          return GuichetDeparture(
            uuid: 'dep-${origin.uuid}-${destination.uuid}-$i',
            lineLabel: '${origin.name} → ${destination.name}',
            comfortLabel: g.comfort,
            departsAt: departsAt,
            arrivesAt: departsAt.add(const Duration(hours: 5, minutes: 30)),
            originName: origin.name,
            destinationName: destination.name,
            originStopUuid: 'stop-${origin.uuid}',
            destinationStopUuid: 'stop-${destination.uuid}',
            priceAmount: g.price,
            currency: 'XOF',
            seatsTotal: 56,
            seatsAvailable: g.free,
            originCountry: origin.country,
            destinationCountry: destination.country,
          );
        }(),
    ];

    return departures;
  }

  @override
  Future<Result<List<SaleSeat>>> seats(GuichetDeparture departure) async {
    await _delay;

    // Bus complet (14 rangées × A/B/C/D = 56 sièges). Le nombre de places
    // encore libres suit `seatsAvailable` du départ choisi, pour rester
    // cohérent avec la liste.
    final int libres = departure.seatsAvailable;
    final List<String> plan = <String>[
      for (int row = 1; row <= 14; row++)
        for (final String col in <String>['A', 'B', 'C', 'D']) '$row$col',
    ];
    final Set<String> vendables = plan.take(libres).toSet();

    return Result<List<SaleSeat>>.success(<SaleSeat>[
      for (int row = 1; row <= 14; row++)
        for (int col = 0; col < 4; col++)
          () {
            final String code = '$row${<String>['A', 'B', 'C', 'D'][col]}';
            return SaleSeat(
              code: code,
              available: vendables.contains(code),
              row: row,
              column: col + 1,
            );
          }(),
    ]);
  }

  @override
  Future<Result<GuichetBooking>> book({
    required GuichetDeparture departure,
    required List<GuichetTraveller> travellers,
    required String idempotencyKey,
    GuichetDeparture? returnDeparture,
    List<String> returnSeatCodes = const <String>[],
  }) async {
    await _delay;

    final DateTime now = DateTime.now();
    _travellers = travellers;

    return Result<GuichetBooking>.success(
      GuichetBooking(
        reservationUuid: 'demo-$idempotencyKey',
        reference: 'KG-${_reference(now, departure.uuid)}',
        totalAmount:
            (departure.priceAmount + (returnDeparture?.priceAmount ?? 0)) *
            travellers.length,
        currency: departure.currency,
        seatCodes: travellers.map((GuichetTraveller t) => t.seatCode).toList(),
        // Une réservation est tenue 2 h en démo.
        expiresAt: now.add(const Duration(hours: 2)),
      ),
    );
  }

  @override
  Future<Result<List<GuichetPaymentOption>>> paymentOptions() async {
    await _delay;

    return const Result<List<GuichetPaymentOption>>.success(
      <GuichetPaymentOption>[
        GuichetPaymentOption(
          method: 'mobile_money',
          provider: 'mtn_momo',
          label: 'MTN MoMo',
          networks: <GuichetNetwork>[
            GuichetNetwork(code: 'mtn_momo', label: 'MTN MoMo'),
          ],
          pollingIntervalSeconds: 3,
        ),
        GuichetPaymentOption(
          method: 'mobile_money',
          provider: 'fedapay',
          label: 'FedaPay',
          networks: <GuichetNetwork>[
            GuichetNetwork(code: 'mtn_momo', label: 'MTN MoMo'),
            GuichetNetwork(code: 'moov_flooz', label: 'Moov Flooz'),
          ],
          pollingIntervalSeconds: 3,
        ),
      ],
    );
  }

  int _verifications = 0;

  @override
  Future<Result<GuichetPayment>> pay({
    required String reservationUuid,
    required GuichetPaymentOption option,
    required String phone,
    required String idempotencyKey,
    String? network,
  }) async {
    await _delay;
    _verifications = 0;

    // En attente d'abord, pour montrer l'écran qui attend la validation
    // sur le téléphone du payeur.
    return Result<GuichetPayment>.success(
      GuichetPayment(
        uuid: 'payment-$idempotencyKey',
        status: GuichetPaymentStatus.pending,
        pollingIntervalSeconds: option.pollingIntervalSeconds ?? 3,
      ),
    );
  }

  @override
  Future<Result<GuichetPayment>> verifyPayment(String paymentUuid) async {
    await _delay;
    _verifications++;

    return Result<GuichetPayment>.success(
      GuichetPayment(
        uuid: paymentUuid,
        status: _verifications < 2
            ? GuichetPaymentStatus.pending
            : GuichetPaymentStatus.confirmed,
        pollingIntervalSeconds: 3,
      ),
    );
  }

  /// Référence courte déterministe-ish (6 caractères hexadécimaux).
  static String _reference(DateTime now, String seed) {
    final int mix = now.millisecondsSinceEpoch ^ seed.hashCode;
    return mix.toRadixString(16).toUpperCase().padLeft(6, '0').substring(0, 6);
  }

  List<GuichetTraveller> _travellers = const <GuichetTraveller>[];

  @override
  Future<Result<List<GuichetTicket>>> tickets(String reservationUuid) async {
    await _delay;

    return Result<List<GuichetTicket>>.success(<GuichetTicket>[
      for (int i = 0; i < _travellers.length; i++)
        GuichetTicket(
          uuid: '$reservationUuid-$i',
          shortCode: 'KD${(4821 + i * 137).toString()}',
          // Démo : un QR lisible mais non signé, refusé à l'embarquement.
          qrCode: 'DEMO.$reservationUuid.$i',
          passengerName: _travellers[i].fullName,
          seatCode: _travellers[i].seatCode,
        ),
    ]);
  }
}
