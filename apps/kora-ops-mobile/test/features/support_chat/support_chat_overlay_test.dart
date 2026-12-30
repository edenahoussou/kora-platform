import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/app/router/app_routes.dart';
import 'package:kora_ops_mobile/features/support_chat/presentation/widgets/support_chat_overlay.dart';

void main() {
  group('SupportChatOverlay', () {
    test('masqué là où il recouvrirait le contenu', () {
      for (final String path in <String>[
        AppRoutes.home,
        AppRoutes.tripExpenseForm,
        AppRoutes.venteGuichet,
        AppRoutes.caisse,
        AppRoutes.supportChat,
      ]) {
        expect(SupportChatOverlay.showsOn(path), isFalse, reason: path);
      }
    });

    test('reste accessible sur les autres onglets et sur un incident', () {
      for (final String path in <String>[
        AppRoutes.tournee,
        AppRoutes.scanBoarding,
        AppRoutes.descenteAnticipee,
        AppRoutes.profil,
        AppRoutes.incidentReport,
      ]) {
        expect(SupportChatOverlay.showsOn(path), isTrue, reason: path);
      }
    });

    test('se place au-dessus de « Envoyer le signalement »', () {
      // Marge de la page (16) + hauteur du bouton (48).
      expect(
        SupportChatOverlay.bottomOn(AppRoutes.incidentReport),
        greaterThan(16 + 48),
      );
      expect(SupportChatOverlay.bottomOn(AppRoutes.tournee), 88);
      expect(SupportChatOverlay.bottomOn(AppRoutes.tripLog), 16);
    });
  });
}
