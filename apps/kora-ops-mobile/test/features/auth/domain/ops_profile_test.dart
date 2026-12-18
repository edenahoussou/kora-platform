import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/features/auth/domain/entities/auth_user.dart';
import 'package:kora_ops_mobile/features/auth/domain/entities/ops_profile.dart';

AuthUser user({
  List<String> permissions = const <String>[],
  List<String> roles = const <String>[],
}) => AuthUser(
  uuid: 'u-1',
  name: 'Awa Guichet',
  email: 'awa@kora.test',
  permissions: permissions,
  roles: roles,
);

// Extraits de `SystemRole::permissions()` côté backend.
const List<String> agencyAgent = <String>[
  'counter-sales.create',
  'cash.open',
  'cash.close',
  'cash.view',
  'departures.view',
  'tickets.issue',
];
const List<String> agencyManager = <String>[
  ...agencyAgent,
  'cash.view-agency',
  'cash.approve-variance',
];
const List<String> conductor = <String>[
  'boarding.scan',
  'departures.progress',
  'departures.view',
  'trip-logs.create',
];
const List<String> driver = <String>[
  'departures.progress',
  'departures.view',
  'trip-logs.create',
];

void main() {
  test('les permissions décident du métier', () {
    expect(
      OpsProfile.of(user(permissions: agencyAgent)).kind,
      OpsProfileKind.agencyAgent,
    );
    expect(
      OpsProfile.of(user(permissions: agencyManager)).kind,
      OpsProfileKind.agencyManager,
    );
    expect(
      OpsProfile.of(user(permissions: conductor)).kind,
      OpsProfileKind.conductor,
    );
    expect(
      OpsProfile.of(
        user(permissions: driver, roles: <String>['bus_driver']),
      ).kind,
      OpsProfileKind.driver,
    );
  });

  test('un rôle change de droits : l’app suit les permissions', () {
    // Un convoyeur à qui le backend donnerait la vente au comptoir et la
    // caisse est traité en agence.
    expect(
      OpsProfile.of(
        user(
          permissions: <String>[...conductor, ...agencyAgent],
          roles: <String>['conductor'],
        ),
      ).isAgency,
      isTrue,
    );
  });

  test('ancien cache sans permissions : le rôle sert de repli', () {
    expect(
      OpsProfile.of(user(roles: <String>['agency_agent'])).kind,
      OpsProfileKind.agencyAgent,
    );
    expect(
      OpsProfile.of(user(roles: <String>['conductor'])).kind,
      OpsProfileKind.conductor,
    );
    expect(OpsProfile.of(user()).kind, OpsProfileKind.other);
    expect(OpsProfile.of(null).kind, OpsProfileKind.other);
  });

  test('profil de recette imposé, valeur inconnue ignorée', () {
    final AuthUser convoyeur = user(permissions: conductor);
    expect(OpsProfile.of(convoyeur, demo: 'agent').isAgency, isTrue);
    expect(
      OpsProfile.of(convoyeur, demo: 'manager').kind,
      OpsProfileKind.agencyManager,
    );
    expect(OpsProfile.of(convoyeur, demo: 'pilote').isConductor, isTrue);
  });

  test('qui vend des billets', () {
    expect(OpsProfile.of(user(permissions: agencyAgent)).sellsTickets, isTrue);
    expect(OpsProfile.of(user(permissions: conductor)).sellsTickets, isTrue);
    expect(
      OpsProfile.of(
        user(permissions: driver, roles: <String>['bus_driver']),
      ).sellsTickets,
      isFalse,
    );
  });
}
