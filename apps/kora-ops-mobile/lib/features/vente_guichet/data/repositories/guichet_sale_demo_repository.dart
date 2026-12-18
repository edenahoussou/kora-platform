import 'dart:typed_data';

import '../../../../core/errors/failures.dart';
import '../../../../core/result/result.dart';
import '../../../caisse/data/repositories/caisse_demo_repository.dart';
import '../../../caisse/domain/entities/cash_session.dart';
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
  GuichetSaleDemoRepository({CaisseDemoRepository? caisse}) : _caisse = caisse;

  /// Caisse démo où entrent les encaissements au comptoir.
  final CaisseDemoRepository? _caisse;

  /// Paiements au comptoir déjà enregistrés, par clé d'idempotence.
  final Map<String, GuichetPayment> _counterPayments =
      <String, GuichetPayment>{};

  /// Voyageurs et statut de chaque réservation démo, pour relire une vente
  /// passée depuis « Mes ventes ».
  final Map<String, List<GuichetTraveller>> _travellersOf =
      <String, List<GuichetTraveller>>{};
  final Map<String, String> _statusOf = <String, String>{};

  /// Paiement passerelle → réservation, pour la marquer payée à la
  /// confirmation.
  final Map<String, String> _reservationOfPayment = <String, String>{};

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
    final String reservationUuid = 'demo-$idempotencyKey';
    _travellersOf[reservationUuid] = travellers;
    _statusOf.putIfAbsent(reservationUuid, () => 'held');

    return Result<GuichetBooking>.success(
      GuichetBooking(
        reservationUuid: reservationUuid,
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
    _reservationOfPayment['payment-$idempotencyKey'] = reservationUuid;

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
  Future<Result<GuichetPayment>> payAtCounter({
    required String reservationUuid,
    required int amount,
    required CounterPayment payment,
    required String idempotencyKey,
  }) async {
    await _delay;
    final GuichetPayment? replay = _counterPayments[idempotencyKey];
    if (replay != null) return Result<GuichetPayment>.success(replay);

    if (payment case CashCounterPayment(
      :final int receivedAmount,
    ) when receivedAmount < amount) {
      return const Result<GuichetPayment>.failure(
        ValidationFailure('Le montant reçu ne couvre pas le total.'),
      );
    }
    final bool recorded =
        _caisse?.recordInflow(
          kind: payment is CashCounterPayment
              ? CashLedgerKind.cash
              : CashLedgerKind.mobileMoney,
          amount: amount,
          accountUuid: payment is MobileMoneyCounterPayment
              ? payment.accountUuid
              : null,
        ) ??
        true;
    if (!recorded) {
      return const Result<GuichetPayment>.failure(
        ValidationFailure('Ouvrez votre caisse avant d’encaisser.'),
      );
    }

    final GuichetPayment confirmed = GuichetPayment(
      uuid: 'counter-$idempotencyKey',
      status: GuichetPaymentStatus.confirmed,
    );
    _counterPayments[idempotencyKey] = confirmed;
    _statusOf[reservationUuid] = 'ticketed';

    return Result<GuichetPayment>.success(confirmed);
  }

  @override
  Future<Result<GuichetPayment>> verifyPayment(String paymentUuid) async {
    await _delay;
    _verifications++;
    final bool confirmed = _verifications >= 2;
    final String? reservationUuid = _reservationOfPayment[paymentUuid];
    if (confirmed && reservationUuid != null) {
      _statusOf[reservationUuid] = 'ticketed';
    }

    return Result<GuichetPayment>.success(
      GuichetPayment(
        uuid: paymentUuid,
        status: confirmed
            ? GuichetPaymentStatus.confirmed
            : GuichetPaymentStatus.pending,
        pollingIntervalSeconds: 3,
      ),
    );
  }

  @override
  Future<Result<String?>> reservationStatus(String reservationUuid) async {
    await _delay;

    return Result<String?>.success(_statusOf[reservationUuid]);
  }

  /// Référence courte déterministe-ish (6 caractères hexadécimaux).
  static String _reference(DateTime now, String seed) {
    // Les chiffres de poids faible : ceux de poids fort ne changent qu'au
    // bout de plusieurs minutes, et deux ventes rapprochées partageaient
    // la même référence.
    final int mix = (now.microsecondsSinceEpoch ^ seed.hashCode) & 0xFFFFFF;
    return mix.toRadixString(16).toUpperCase().padLeft(6, '0');
  }

  @override
  Future<Result<List<GuichetTicket>>> tickets(String reservationUuid) async {
    await _delay;
    final List<GuichetTraveller> travellers =
        _travellersOf[reservationUuid] ?? const <GuichetTraveller>[];

    return Result<List<GuichetTicket>>.success(<GuichetTicket>[
      for (int i = 0; i < travellers.length; i++)
        GuichetTicket(
          uuid: '$reservationUuid-$i',
          shortCode: 'KD${(4821 + i * 137).toString()}',
          // Démo : un QR lisible mais non signé, refusé à l'embarquement.
          qrCode: 'DEMO.$reservationUuid.$i',
          passengerName: travellers[i].fullName,
          seatCode: travellers[i].seatCode,
        ),
    ]);
  }

  @override
  Future<Result<Uint8List>> ticketPdf(String ticketUuid) async {
    await _delay;
    return const Result<Uint8List>.failure(
      ServerFailure('Démo : pas de PDF de billet sans serveur.'),
    );
  }
}
