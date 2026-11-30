import { usePage } from '@inertiajs/react';
import { AlertCircleIcon } from 'lucide-react';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';

/** One notice per publishing account that needs reconnecting (PostSyncer or SocialReins). */
export function AccountAlerts() {
    const { accountAlerts } = usePage().props;

    if (accountAlerts.length === 0) {
        return null;
    }

    return (
        <div className="flex flex-col gap-2 px-6 pt-4 md:px-4">
            {accountAlerts.map((alert) => (
                <Alert key={alert.id} variant="destructive">
                    <AlertCircleIcon />
                    <AlertTitle>
                        {alert.severity === 'reconnect'
                            ? 'An account needs reconnecting'
                            : 'An account sign-in ends soon'}
                    </AlertTitle>
                    <AlertDescription>{alert.message}</AlertDescription>
                </Alert>
            ))}
        </div>
    );
}
