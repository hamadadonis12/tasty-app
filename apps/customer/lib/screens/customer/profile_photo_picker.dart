import 'dart:io';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:image_picker/image_picker.dart';

import '../../state/app_state.dart';
import '../../l10n/tr.dart';

/// The profile picture: a photo the customer picked on this phone, or their
/// initials (audit CA-31).
///
/// There used to be a stock photograph of a stranger here, shown to every
/// customer - and to guests - as though it were them.
class ProfileAvatar extends StatelessWidget {
  const ProfileAvatar({super.key, this.radius = 36});
  final double radius;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return ListenableBuilder(
      listenable: AppState.instance,
      builder: (context, _) {
        final s = AppState.instance;
        final path = s.avatarFilePath;
        if (path != null) {
          return CircleAvatar(radius: radius, backgroundImage: FileImage(File(path)));
        }
        final initials = s.initials;
        return CircleAvatar(
          key: const Key('profile-avatar-initials'),
          radius: radius,
          backgroundColor: scheme.primaryContainer,
          foregroundColor: scheme.onPrimaryContainer,
          child: initials.isEmpty
              ? Icon(Icons.person_outline, size: radius)
              : Text(
                  initials,
                  style: TextStyle(fontSize: radius * 0.7, fontWeight: FontWeight.w700),
                ),
        );
      },
    );
  }
}

final ImagePicker _imagePicker = ImagePicker();

/// Pick a photo from the camera or gallery and set it as the avatar.
///
/// Pops [sheetCtx] (the picker sheet) first so the result snackbar shows over
/// the profile screen. Errors (cancelled, permission denied) surface a
/// snackbar rather than crashing.
Future<void> _pickPhoto(BuildContext sheetCtx, ImageSource source) async {
  HapticFeedback.selectionClick();
  final messenger = ScaffoldMessenger.of(sheetCtx);
  try {
    final XFile? file = await _imagePicker.pickImage(
      source: source,
      maxWidth: 1024,
      maxHeight: 1024,
      imageQuality: 85,
    );
    if (file == null) return; // user cancelled
    AppState.instance.setAvatarFile(file.path);
    if (sheetCtx.mounted) Navigator.of(sheetCtx).pop();
    messenger.showSnackBar(
      SnackBar(
        content: Text(tr('Profile photo updated')),
        behavior: SnackBarBehavior.floating,
      ),
    );
  } catch (_) {
    messenger.showSnackBar(
      SnackBar(
        content: Text(
          source == ImageSource.camera
              ? tr("Couldn't open the camera. Check app permissions.")
              : tr("Couldn't open your photos. Check app permissions."),
        ),
        behavior: SnackBarBehavior.floating,
      ),
    );
  }
}

/// Opens the profile-photo picker. Lets the customer take a photo, choose one
/// from their gallery, or remove their current photo.
Future<void> showProfilePhotoPicker(BuildContext context) async {
  HapticFeedback.lightImpact();
  await showModalBottomSheet<void>(
    context: context,
    showDragHandle: false, // draws its own handle
    backgroundColor: Theme.of(context).colorScheme.surfaceContainerLowest,
    shape: const RoundedRectangleBorder(
      borderRadius: BorderRadius.vertical(top: Radius.circular(TastyRadii.xxl)),
    ),
    builder: (sheetCtx) {
      final scheme = Theme.of(sheetCtx).colorScheme;
      final text = Theme.of(sheetCtx).textTheme;
      return SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(
            TastySpacing.marginPage,
            TastySpacing.stackMd,
            TastySpacing.marginPage,
            TastySpacing.sectionGap,
          ),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Center(
                child: Container(
                  width: 40,
                  height: 4,
                  decoration: BoxDecoration(
                    color: scheme.outlineVariant,
                    borderRadius: TastyRadii.fullRadius,
                  ),
                ),
              ),
              const SizedBox(height: 14),
              Text(tr('Change your photo'), style: text.titleLarge),
              const SizedBox(height: TastySpacing.stackMd),

              // ── Upload from the phone ──
              Row(
                children: [
                  Expanded(
                    child: _PhotoSourceButton(
                      icon: Icons.photo_camera_outlined,
                      label: tr('Take photo'),
                      onTap: () => _pickPhoto(sheetCtx, ImageSource.camera),
                    ),
                  ),
                  const SizedBox(width: TastySpacing.stackMd),
                  Expanded(
                    child: _PhotoSourceButton(
                      icon: Icons.photo_library_outlined,
                      label: tr('Choose from gallery'),
                      onTap: () => _pickPhoto(sheetCtx, ImageSource.gallery),
                    ),
                  ),
                ],
              ),

              const SizedBox(height: TastySpacing.stackMd),
              // Said plainly: the account has no photo, so this one stays
              // on this phone.
              Text(
                tr('Your photo stays on this phone. It is not added to your account.'),
                style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
              ),

              // ── Remove a locally uploaded photo ──
              ListenableBuilder(
                listenable: AppState.instance,
                builder: (context, _) {
                  if (AppState.instance.avatarFilePath == null) {
                    return const SizedBox.shrink();
                  }
                  return Padding(
                    padding: const EdgeInsets.only(top: TastySpacing.stackSm),
                    child: TextButton.icon(
                      onPressed: () {
                        HapticFeedback.selectionClick();
                        AppState.instance.clearAvatar();
                        Navigator.of(sheetCtx).pop();
                      },
                      icon: Icon(Icons.delete_outline, color: scheme.error),
                      label: Text(
                        tr('Remove photo'),
                        style: TextStyle(color: scheme.error),
                      ),
                    ),
                  );
                },
              ),
            ],
          ),
        ),
      );
    },
  );
}

class _PhotoSourceButton extends StatelessWidget {
  const _PhotoSourceButton({
    required this.icon,
    required this.label,
    required this.onTap,
  });
  final IconData icon;
  final String label;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Material(
      color: scheme.surfaceContainerLow,
      borderRadius: TastyRadii.lgRadius,
      child: InkWell(
        borderRadius: TastyRadii.lgRadius,
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.symmetric(vertical: 18, horizontal: 12),
          child: Column(
            children: [
              Icon(icon, color: scheme.onSurface, size: 26),
              const SizedBox(height: 8),
              Text(
                label,
                textAlign: TextAlign.center,
                style: text.labelLarge?.copyWith(fontWeight: FontWeight.w600),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
