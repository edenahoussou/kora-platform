// L'abandon d'un envoi, vu du cubit.
//
// `POST parcels/{uuid}/cancel` n'est accepté que tant que rien n'est
// encaissé : `preregistered` ou `weighed`, 409 partout ailleurs. L'app
// masque le geste là où il échouerait, mais ne présume jamais du
// résultat — entre l'affichage et la pression, le guichet a pu
// encaisser, et c'est alors le serveur qui a le dernier mot.

import 'package:dartz/dartz.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_app_passenger/core/error/failures.dart';
import 'package:kora_app_passenger/features/colis/domain/entities/colis_parcel.dart';
import 'package:kora_app_passenger/features/colis/domain/repositories/colis_repository.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_parcel_cubit.dart';

class _Server implements ColisRepository {
  _Server({this.closed});

  /// Le dossier fermé rendu par le serveur, ou `null` pour un refus.
  final ColisParcel? closed;

  final List<String> cancelled = [];

  @override
  Future<Either<Failure, ColisParcel>> cancel(String uuid) async {
    cancelled.add(uuid);

    return closed == null
        ? const Left(
            ServerFailure(
              'Le colis ne peut pas être annulé dans son statut actuel.',
            ),
          )
        : Right(closed!);
  }

  @override
  dynamic noSuchMethod(Invocation invocation) =>
      Future<Either<Failure, Never>>.value(
        const Left(ServerFailure('appel inattendu')),
      );
}

const _waiting = ColisParcel(
  uuid: 'p1',
  status: 'preregistered',
  weightGrams: 5000,
  declaredGrams: 5000,
  inspectionState: 'pending_inspection',
);

void main() {
  test('le dossier fermé remplace celui qu’on tenait', () async {
    final server = _Server(
      closed: const ColisParcel(
        uuid: 'p1',
        status: 'cancelled',
        weightGrams: 5000,
        declaredGrams: 5000,
        inspectionState: 'pending_inspection',
      ),
    );
    final cubit = ColisParcelCubit(server);

    await cubit.cancel('p1');

    expect(server.cancelled, ['p1']);
    expect(cubit.state.parcel?.status, 'cancelled');
    // Fermé, il ne s'annule plus : le geste disparaît de lui-même.
    expect(cubit.state.canCancel, isFalse);
  });

  test('un refus garde le dossier et dit pourquoi', () async {
    // Le guichet a encaissé entre l'affichage et la pression : l'envoi
    // reste ce qu'il est, et le message est celui du serveur.
    final cubit = ColisParcelCubit(_Server());

    final result = await cubit.cancel('p1');

    expect(result, isNull);
    expect(
      cubit.state.message,
      'Le colis ne peut pas être annulé dans son statut actuel.',
    );
  });

  test('un envoi pré-enregistré ou pesé s’annule, les autres non', () {
    expect(_waiting.canCancel, isTrue);
    expect(_weighed.canCancel, isTrue);
    expect(_paid.canCancel, isFalse);

    // Le signalement, lui, veut une référence logistique : le serveur
    // répond 409 tant qu'elle n'existe pas.
    expect(_waiting.canReportIncident, isFalse);
    expect(_paid.canReportIncident, isTrue);
  });
}

const _weighed = ColisParcel(
  uuid: 'p2',
  status: 'weighed',
  weightGrams: 5400,
  declaredGrams: 5000,
  inspectionState: 'accepted',
);

const _paid = ColisParcel(
  uuid: 'p3',
  status: 'registered',
  weightGrams: 5400,
  declaredGrams: 5000,
  inspectionState: 'accepted',
  reference: 'KC-20261206-00042',
);
