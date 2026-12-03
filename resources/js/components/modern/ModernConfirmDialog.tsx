import React from 'react';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { ModernButton } from './ModernButton';
import { AlertTriangle, CheckCircle, Info, LoaderCircle, RotateCwFadingClock, ScanQrCode, XCircle } from 'lucide-react';

export type ConfirmType = 'danger' | 'warning' | 'info' | 'success' | 'purple' | 'floating';

interface ModernConfirmDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  title: string;
  description: string;
  confirmText?: string;
  cancelText?: string;
  type?: ConfirmType;
  onConfirm: () => void | Promise<void>;
  onCancel?: () => void;
}

const confirmConfig = {
  danger: {
    icon: XCircle,
    color: '#EF4444',
    variant: 'delete' as const,
  },
  warning: {
    icon: AlertTriangle,
    color: '#F59E0B',
    variant: 'edit' as const,
  },
  info: {
    icon: Info,
    color: '#3E9AF4',
    variant: 'primary' as const,
  },
  success: {
    icon: CheckCircle,
    color: '#10B981',
    variant: 'add' as const,
  },
  purple: {
    icon: ScanQrCode,
    color: '#8B5CF6',
    variant: 'print' as const,
  },
  floating: {
    icon: RotateCwFadingClock,
    color: '#F97316',
    variant: 'repo' as const,
  },
};

export const ModernConfirmDialog: React.FC<ModernConfirmDialogProps> = ({
  open,
  onOpenChange,
  title,
  description,
  confirmText = 'Confirm',
  cancelText = 'Cancel',
  type = 'info',
  onConfirm,
  onCancel,
}) => {
  const [isConfirming, setIsConfirming] = React.useState(false);
  const config = confirmConfig[type];
  const Icon = config.icon;

  const handleConfirm = async () => {
    if (isConfirming) return;

    setIsConfirming(true);
    try {
      await onConfirm();
      onOpenChange(false);
    } finally {
      setIsConfirming(false);
    }
  };

  const handleCancel = () => {
    if (onCancel) onCancel();
    onOpenChange(false);
  };

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-w-md">
        <DialogHeader>
          <div className="flex items-center gap-3 mb-2">
            <div
              className="w-12 h-12 rounded-full flex items-center justify-center"
              style={{ backgroundColor: `${config.color}20` }}
            >
              <Icon className="w-6 h-6" style={{ color: config.color }} />
            </div>
            <DialogTitle className="text-xl font-bold text-gray-900">
              {title}
            </DialogTitle>
          </div>
          <DialogDescription className="text-gray-600 pl-15">
            {description}
          </DialogDescription>
        </DialogHeader>
        <DialogFooter className="gap-2 mt-4">
          <ModernButton
            type="button"
            variant="toggle"
            onClick={handleCancel}
          >
            {cancelText}
          </ModernButton>
          <ModernButton
            type="button"
            variant={config.variant}
            onClick={handleConfirm}
            disabled={isConfirming}
          >
            {isConfirming && <LoaderCircle className="w-4 h-4 animate-spin" />}
            {isConfirming ? 'Saving...' : confirmText}
          </ModernButton>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
};
