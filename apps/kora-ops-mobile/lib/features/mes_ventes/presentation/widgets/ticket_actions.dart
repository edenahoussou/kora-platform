import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_design_system/flutter_design_system.dart'
    hide KoraDialogs;
import 'package:printing/printing.dart';

import '../../../../app/config/app_config.dart';
import '../../../../app/config/terminal_mode.dart';
import '../../../../core/errors/failures.dart';
import '../../../../core/result/result.dart';
import '../../../../core/services/kora_dialogs.dart';
import '../../../../injection/injection.dart';
import '../../../printing/domain/entities/ticket_payload.dart';
import '../../../printing/domain/usecases/print_ticket.dart';
import '../../../vente_guichet/domain/entities/guichet_sale_outcome.dart';
import '../../data/mes_ventes_repository.dart';
import '../../domain/entities/counter_sale.dart';
import 'vente_format.dart';

/// Ce que l'agent peut faire d'un billet, comme au guichet web
/// (« Télécharger le PDF ») : le partager au voyageur, l'enregistrer sur
/// le téléphone, l'imprimer ou l'envoyer directement par WhatsApp.
enum TicketAction {
  share('Partager', Icons.share_rounded),
  download('Télécharger', Icons.download_rounded),
  print('Imprimer', Icons.print_rounded),
  whatsapp('WhatsApp', Icons.chat_rounded);

  const TicketAction(this.label, this.icon);

  final String label;
  final IconData icon;
}

/// La rangée « Partager · Télécharger · Imprimer · WhatsApp ».
///
/// [actions] : les boutons montrés, dans cet ordre (tous par défaut).
class TicketActionsBar extends StatelessWidget {
  const TicketActionsBar({
    super.key,
    required this.onAction,
    this.actions = TicketAction.values,
  });

  final ValueChanged<TicketAction> onAction;
  final List<TicketAction> actions;

  @override
  Widget build(BuildContext context) {
    return Row(
      children: <Widget>[
        for (final TicketAction action in actions) ...<Widget>[
          if (action != actions.first) const SizedBox(width: 8),
          Expanded(
            child: _ActionButton(action: action, onTap: () => onAction(action)),
          ),
        ],
      ],
    );
  }
}

class _ActionButton extends StatelessWidget {
  const _ActionButton({required this.action, required this.onTap});

  final TicketAction action;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    // Fond et texte adaptatifs : sur la card à fond sombre (mode nuit), un
    // bouton et un libellé navy disparaîtraient.
    final KoraColors colors = context.koraColors;

    return Material(
      color: colors.textPrimary.withValues(alpha: .07),
      borderRadius: BorderRadius.circular(AppRadius.input),
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(AppRadius.input),
        child: Padding(
          padding: const EdgeInsets.symmetric(vertical: 10),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: <Widget>[
              Icon(
                action.icon,
                size: 18,
                color: action == TicketAction.whatsapp
                    ? _whatsappGreen
                    : colors.textPrimary,
              ),
              const SizedBox(height: 4),
              Text(
                action.label,
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: TextStyle(
                  color: colors.textPrimary,
                  fontSize: 11,
                  fontWeight: FontWeight.w800,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// Le vert de WhatsApp, pour reconnaître le bouton d'un coup d'œil.
const Color _whatsappGreen = Color(0xFF25D366);

/// Canal Android des billets (`TicketFileChannel`) : Téléchargements et
/// WhatsApp.
const MethodChannel _ticketFiles = MethodChannel('kora.ops/ticket_files');

/// Une action lancée depuis la carte d'une vente : un seul billet, on
/// agit tout de suite ; plusieurs, l'agent choisit lequel (ou tous pour
/// le téléchargement).
Future<void> runSaleAction(
  BuildContext context,
  CounterSale sale,
  TicketAction action,
) async {
  KoraDialogs.showLoading(context, message: 'Lecture des billets…');
  final Result<List<GuichetTicket>> result = await getIt<MesVentesRepository>()
      .tickets(sale.reservationUuid);
  if (!context.mounted) return;
  KoraDialogs.hideLoading(context);

  final List<GuichetTicket>? tickets = result.when(
    onSuccess: (List<GuichetTicket> value) => value,
    onFailure: (Failure failure) {
      unawaited(
        KoraDialogs.error(
          context,
          title: 'Billets indisponibles',
          description: failure.message,
        ),
      );
      return null;
    },
  );
  if (tickets == null) return;
  if (tickets.isEmpty) {
    await KoraDialogs.info(
      context,
      title: 'Billets pas encore émis',
      description: 'Réessayez dans un instant : le serveur émet les billets.',
    );
    return;
  }
  if (tickets.length == 1) {
    await runTicketAction(context, sale, tickets.single, action);
    return;
  }

  final List<GuichetTicket>? chosen =
      await showModalBottomSheet<List<GuichetTicket>>(
        context: context,
        showDragHandle: true,
        builder: (BuildContext context) =>
            _TicketPicker(tickets: tickets, action: action),
      );
  if (chosen == null || !context.mounted) return;
  for (final GuichetTicket ticket in chosen) {
    if (!context.mounted) return;
    await runTicketAction(
      context,
      sale,
      ticket,
      action,
      quiet: chosen.length > 1,
    );
  }
  // iOS n'a pas de dossier Téléchargements : chaque billet vient de passer
  // par la feuille de partage.
  if (chosen.length > 1 &&
      context.mounted &&
      defaultTargetPlatform != TargetPlatform.iOS) {
    await KoraDialogs.success(
      context,
      title: 'Billets téléchargés',
      description:
          '${chosen.length} billets enregistrés dans les Téléchargements.',
    );
  }
}

/// Partage, enregistre ou imprime un billet.
///
/// [quiet] : téléchargement en série, sans message à chaque billet.
Future<void> runTicketAction(
  BuildContext context,
  CounterSale sale,
  GuichetTicket ticket,
  TicketAction action, {
  bool quiet = false,
}) async {
  // Sur le P501, l'imprimante thermique intégrée imprime le billet PDF.
  final bool thermal =
      action == TicketAction.print &&
      AppConfig.instance.terminalMode == TerminalMode.p501 &&
      !AppConfig.instance.useMockHardware;

  KoraDialogs.showLoading(context, message: 'Préparation du billet…');
  final Result<Uint8List> result = await getIt<MesVentesRepository>().ticketPdf(
    ticket.uuid,
  );
  if (!context.mounted) return;
  KoraDialogs.hideLoading(context);

  final Uint8List? bytes = result.when(
    onSuccess: (Uint8List value) => value,
    onFailure: (Failure failure) {
      // Hors réseau, le P501 imprime quand même le billet, en version texte.
      if (thermal) return null;
      unawaited(
        KoraDialogs.error(
          context,
          title: 'PDF indisponible',
          description: failure.message,
        ),
      );
      return null;
    },
  );
  if (thermal) {
    await _printOnThermal(context, sale, ticket, pdf: bytes);
    return;
  }
  if (bytes == null) return;

  final String name = ticketPdfName(ticket);
  switch (action) {
    case TicketAction.share:
      await Printing.sharePdf(bytes: bytes, filename: '$name.pdf');
    case TicketAction.print:
      await Printing.layoutPdf(name: name, onLayout: (_) async => bytes);
    case TicketAction.whatsapp:
      await _sendOnWhatsApp(context, sale, ticket, bytes, name);
    case TicketAction.download:
      if (!await _saveToDownloads(bytes, '$name.pdf')) {
        // Android trop ancien ou stockage refusé : le partage permet aussi
        // d'enregistrer le fichier.
        if (!context.mounted) return;
        await Printing.sharePdf(bytes: bytes, filename: '$name.pdf');
        return;
      }
      if (quiet || !context.mounted) return;
      await KoraDialogs.success(
        context,
        title: 'Billet téléchargé',
        description: '$name.pdf est dans les Téléchargements du téléphone.',
      );
  }
}

/// Enregistre le PDF dans le dossier public « Download » du téléphone,
/// celui que l'agent ouvre dans « Fichiers » (voir `TicketFileChannel`).
/// `false` si ce n'est pas possible ici.
Future<bool> _saveToDownloads(Uint8List bytes, String fileName) async {
  try {
    final String? outcome = await _ticketFiles.invokeMethod<String>(
      'saveToDownloads',
      <String, Object?>{'bytes': bytes, 'fileName': fileName},
    );
    return outcome == 'saved';
  } on PlatformException {
    return false;
  } on MissingPluginException {
    return false;
  }
}

/// Remet le PDF à WhatsApp, avec un message prêt à envoyer. Sans
/// WhatsApp sur le téléphone, le partage système prend le relais.
Future<void> _sendOnWhatsApp(
  BuildContext context,
  CounterSale sale,
  GuichetTicket ticket,
  Uint8List bytes,
  String name,
) async {
  // Le canal natif n'existe que sur Android. Sur iOS, la feuille de partage
  // propose WhatsApp elle-même.
  if (defaultTargetPlatform == TargetPlatform.iOS) {
    await Printing.sharePdf(bytes: bytes, filename: '$name.pdf');
    return;
  }
  String? outcome;
  try {
    outcome = await _ticketFiles.invokeMethod<String>(
      'sharePdf',
      <String, Object?>{
        'bytes': bytes,
        'fileName': '$name.pdf',
        'text': ticketWhatsAppText(sale, ticket),
      },
    );
  } on PlatformException catch (error) {
    if (!context.mounted) return;
    await KoraDialogs.error(
      context,
      title: 'Envoi impossible',
      description: error.message ?? 'WhatsApp n’a pas pu être ouvert.',
    );
    return;
  } on MissingPluginException {
    outcome = 'not_installed';
  }
  if (outcome == 'sent' || !context.mounted) return;

  await KoraDialogs.info(
    context,
    title: 'WhatsApp introuvable',
    description:
        'WhatsApp n’est pas installé sur ce téléphone : choisissez une autre '
        'application pour envoyer le billet.',
  );
  await Printing.sharePdf(bytes: bytes, filename: '$name.pdf');
}

/// Le message qui accompagne le billet sur WhatsApp.
String ticketWhatsAppText(CounterSale sale, GuichetTicket ticket) {
  final DateTime when = sale.departsAt.toLocal();
  return <String>[
    'Votre billet KORA Express${ticket.passengerName.isEmpty ? '' : ' — ${ticket.passengerName}'}',
    '${sale.lineLabel} · ${ventesDayMonth(when)} ${when.year} à ${ventesTime(when)}',
    if (ticket.seatCode.isNotEmpty) 'Siège ${ticket.seatCode}',
    if (ticket.shortCode.isNotEmpty) 'Code billet : ${ticket.shortCode}',
    'Présentez le QR code du PDF à l’embarquement.',
  ].join('\n');
}

/// `billet-<code>-<voyageur>`, sûr pour un nom de fichier.
String ticketPdfName(GuichetTicket ticket) {
  String slug(String value) => value
      .split(RegExp(r'\s+'))
      .map(normalizeSearch)
      .where((String part) => part.isNotEmpty)
      .join('-');
  return <String>[
    'billet',
    if (ticket.shortCode.isNotEmpty) ticket.shortCode.toUpperCase(),
    if (ticket.passengerName.isNotEmpty) slug(ticket.passengerName),
  ].join('-');
}

Future<void> _printOnThermal(
  BuildContext context,
  CounterSale sale,
  GuichetTicket ticket, {
  Uint8List? pdf,
}) async {
  if (pdf != null) {
    KoraDialogs.showLoading(context, message: 'Impression du billet…');
    final Result<bool> printed = await getIt<PrintTicket>().document(pdf);
    if (!context.mounted) return;
    KoraDialogs.hideLoading(context);
    _reportPrint(context, printed);
    return;
  }
  final DateTime when = sale.departsAt.toLocal();
  final String date =
      '${when.day.toString().padLeft(2, '0')}/'
      '${when.month.toString().padLeft(2, '0')}/${when.year}';
  final Result<bool> result = await getIt<PrintTicket>()(
    TicketPayload(
      tripRoute: sale.lineLabel.replaceAll('→', '-'),
      tripDate: date,
      tripTime: ventesTime(sale.departsAt),
      passengerName: ticket.passengerName,
      seatNumber: ticket.seatCode,
      qrData: ticket.qrCode.isNotEmpty ? ticket.qrCode : ticket.shortCode,
    ),
  );
  if (!context.mounted) return;
  _reportPrint(context, result);
}

void _reportPrint(BuildContext context, Result<bool> result) {
  result.when(
    onSuccess: (bool ok) {
      if (!ok) {
        unawaited(
          KoraDialogs.error(
            context,
            title: 'Impression impossible',
            description: 'Vérifiez le papier de l’imprimante.',
          ),
        );
      }
    },
    onFailure: (Failure failure) => unawaited(
      KoraDialogs.error(
        context,
        title: 'Impression impossible',
        description: failure.message,
      ),
    ),
  );
}

/// Le choix du billet quand la vente en compte plusieurs.
class _TicketPicker extends StatelessWidget {
  const _TicketPicker({required this.tickets, required this.action});

  final List<GuichetTicket> tickets;
  final TicketAction action;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;

    return SafeArea(
      child: ConstrainedBox(
        constraints: BoxConstraints(
          maxHeight: MediaQuery.sizeOf(context).height * .7,
        ),
        child: ListView(
          shrinkWrap: true,
          padding: const EdgeInsets.fromLTRB(
            AppSpacing.md,
            0,
            AppSpacing.md,
            AppSpacing.md,
          ),
          children: <Widget>[
            Text(
              '${action.label} quel billet ?',
              style: AppTextStyles.titleMedium(colors.textPrimary),
            ),
            const SizedBox(height: AppSpacing.sm),
            if (action == TicketAction.download)
              ListTile(
                contentPadding: EdgeInsets.zero,
                leading: const Icon(
                  Icons.download_for_offline_rounded,
                  color: AppColors.kora,
                ),
                title: Text(
                  'Tous les billets (${tickets.length})',
                  style: AppTextStyles.body(
                    colors.textPrimary,
                  ).copyWith(fontWeight: FontWeight.w800),
                ),
                onTap: () => Navigator.of(context).pop(tickets),
              ),
            for (final GuichetTicket ticket in tickets)
              ListTile(
                contentPadding: EdgeInsets.zero,
                leading: Icon(action.icon, color: AppColors.kora),
                title: Text(
                  ticket.passengerName.isEmpty
                      ? 'Billet ${ticket.shortCode}'
                      : ticket.passengerName,
                  style: AppTextStyles.body(
                    colors.textPrimary,
                  ).copyWith(fontWeight: FontWeight.w700),
                ),
                subtitle: Text(
                  'Siège ${ticket.seatCode} · ${ticket.shortCode}',
                  style: AppTextStyles.caption(colors.textMuted),
                ),
                onTap: () => Navigator.of(context).pop(<GuichetTicket>[ticket]),
              ),
          ],
        ),
      ),
    );
  }
}
