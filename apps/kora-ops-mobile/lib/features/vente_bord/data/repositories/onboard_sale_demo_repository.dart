import '../../../../core/result/result.dart';
import '../../domain/entities/onboard_fare.dart';
import '../../domain/entities/onboard_sale.dart';
import '../../domain/entities/onboard_seat.dart';
import '../../domain/entities/onboard_segment.dart';
import '../../domain/repositories/onboard_sale_repository.dart';

/// Un serveur de vente à bord **de démonstration**, en mémoire.
///
/// Échafaudage, et rien d'autre : il n'existe que pour montrer le
/// parcours tant que le backend ne publie pas les routes
/// `onboard-sale/*` (voir `docs/api/plan-api-vente-a-bord-convoyeur.md`).
/// Il n'est jamais branché sans `--dart-define=VENTE_BORD_DEMO=true`, le
/// drapeau refuse de s'activer en production, et ce fichier part le jour
/// où le vrai serveur répond.
///
/// Il répond comme le contrat le ferait, avec un petit délai pour que les
/// états d'attente soient visibles. L'encaissement reste volontairement
/// `pending` une fois avant de confirmer : c'est le cas qui compte, et
/// celui qu'on veut voir à l'écran.
class OnboardSaleDemoRepository implements OnboardSaleRepository {
  int _settlementCalls = 0;

  /// Les voyageurs de la dernière retenue, pour émettre un billet chacun.
  List<OnboardTraveller> _lastTravellers = const <OnboardTraveller>[];
  OnboardFare? _lastFare;

  Future<void> get _delay =>
      Future<void>.delayed(const Duration(milliseconds: 600));

  @override
  Future<Result<OnboardSaleWindow>> saleWindow(String departureUuid) async {
    await _delay;

    return const Result<OnboardSaleWindow>.success(
      OnboardSaleWindow(
        sellable: true,
        currentStopUuid: 'stop-2',
        stops: <OnboardStop>[
          OnboardStop(
            uuid: 'stop-1',
            name: 'Cotonou',
            city: 'Cotonou',
            order: 1,
            boardable: false,
            served: true,
          ),
          OnboardStop(
            uuid: 'stop-2',
            name: 'Bohicon',
            city: 'Bohicon',
            order: 2,
            boardable: true,
            served: false,
          ),
          OnboardStop(
            uuid: 'stop-3',
            name: 'Dassa',
            city: 'Dassa-Zoumè',
            order: 3,
            boardable: true,
            served: false,
          ),
          OnboardStop(
            uuid: 'stop-4',
            name: 'Parakou',
            city: 'Parakou',
            order: 4,
            boardable: false,
            served: false,
          ),
        ],
      ),
    );
  }

  @override
  Future<Result<List<OnboardSeat>>> seats({
    required String departureUuid,
    required String originStopUuid,
    required String destinationStopUuid,
  }) async {
    await _delay;

    // Un bus complet (14 rangées × A/B/C/D), pour que le plan partagé
    // affiche toute la cabine, pas seulement les places libres. Une
    // poignée est vendable sur ce tronçon ; le reste est déjà vendu —
    // c'est ce que montre la légende.
    const Set<String> vendables = <String>{
      '3A',
      '3B',
      '7C',
      '7D',
      '11A',
      '12A',
      '12B',
      '15C',
      '18D',
    };

    return Result<List<OnboardSeat>>.success(<OnboardSeat>[
      for (int row = 1; row <= 14; row++)
        for (int col = 0; col < 4; col++)
          () {
            final String code = '$row${<String>['A', 'B', 'C', 'D'][col]}';
            return OnboardSeat(
              code: code,
              available: vendables.contains(code),
              row: row,
              column: col + 1,
            );
          }(),
    ]);
  }

  @override
  Future<Result<OnboardFare>> quote({
    required String departureUuid,
    required String originStopUuid,
    required String destinationStopUuid,
    int passengers = 1,
  }) async {
    await _delay;

    return Result<OnboardFare>.success(
      OnboardFare(
        quoteUuid: 'quote-preview',
        amount: 6500,
        currency: 'XOF',
        expiresAt: DateTime.now().add(const Duration(minutes: 10)),
      ),
    );
  }

  @override
  Future<Result<OnboardHold>> hold({
    required String departureUuid,
    required OnboardFare fare,
    required String originStopUuid,
    required String destinationStopUuid,
    required List<OnboardTraveller> travellers,
    required String idempotencyKey,
  }) async {
    await _delay;

    // Mémorisé pour émettre un billet par voyageur à l'étape [tickets].
    _lastTravellers = travellers;
    _lastFare = fare;

    return Result<OnboardHold>.success(
      OnboardHold(
        reservationUuid: 'reservation-preview',
        seatCode: travellers.first.seatCode ?? '—',
        expiresAt: DateTime.now().add(const Duration(minutes: 5)),
      ),
    );
  }

  @override
  Future<Result<List<OnboardPaymentOption>>> paymentOptions(
    String departureUuid,
  ) async {
    await _delay;

    // Trois modes, dont les espèces : c'est l'hypothèse la plus large,
    // pour voir le rendu. Le vrai catalogue vient du serveur.
    return const Result<List<OnboardPaymentOption>>.success(
      <OnboardPaymentOption>[
        OnboardPaymentOption(code: 'cash', label: 'Espèces', enabled: true),
        OnboardPaymentOption(
          code: 'mobile_money',
          label: 'MTN MoMo',
          enabled: true,
          requires: <String>['phone', 'mobile_money_network'],
          provider: 'mtn_momo',
        ),
        OnboardPaymentOption(
          code: 'mobile_money',
          label: 'Moov Money',
          enabled: true,
          requires: <String>['phone'],
          provider: 'fedapay',
        ),
      ],
    );
  }

  @override
  Future<Result<OnboardSettlement>> settle({
    required String departureUuid,
    required String reservationUuid,
    required OnboardPaymentOption option,
    required String idempotencyKey,
    int? amountReceived,
    String? payerPhone,
    String? mobileMoneyNetwork,
    String? providerReference,
  }) async {
    await _delay;
    _settlementCalls++;

    // Premier appel : en attente, pour montrer l'écran qui attend sans
    // rien promettre. Le suivant confirme.
    return Result<OnboardSettlement>.success(
      _settlementCalls <= 1
          ? const OnboardSettlement(
              status: OnboardSettlementStatus.pending,
              paymentUuid: 'payment-preview',
              pollingIntervalSeconds: 4,
            )
          : const OnboardSettlement(
              status: OnboardSettlementStatus.confirmed,
              paymentUuid: 'payment-preview',
            ),
    );
  }

  @override
  Future<Result<OnboardSettlement>> settlementStatus({
    required String departureUuid,
    required String paymentUuid,
  }) async {
    await _delay;
    _settlementCalls++;

    return Result<OnboardSettlement>.success(
      _settlementCalls <= 2
          ? const OnboardSettlement(
              status: OnboardSettlementStatus.pending,
              paymentUuid: 'payment-preview',
              pollingIntervalSeconds: 4,
            )
          : const OnboardSettlement(
              status: OnboardSettlementStatus.confirmed,
              paymentUuid: 'payment-preview',
            ),
    );
  }

  @override
  Future<Result<List<OnboardTicket>>> tickets({
    required String departureUuid,
    required String reservationUuid,
  }) async {
    await _delay;

    final List<OnboardTraveller> travellers = _lastTravellers;
    final OnboardFare? fare = _lastFare;
    if (travellers.isEmpty) {
      return const Result<List<OnboardTicket>>.success(<OnboardTicket>[]);
    }

    // Un billet par voyageur retenu, chacun sur son siège.
    return Result<List<OnboardTicket>>.success(<OnboardTicket>[
      for (int i = 0; i < travellers.length; i++)
        OnboardTicket(
          uuid: 'ticket-preview-$i',
          reference: 'KB-20261209-${(4417 + i).toString().padLeft(5, '0')}',
          seatCode: travellers[i].seatCode ?? '—',
          travellerName: travellers[i].fullName,
          originName: 'Bohicon',
          destinationName: 'Parakou',
          amount: fare?.amount ?? 6500,
          currency: fare?.currency ?? 'XOF',
        ),
    ]);
  }
}
