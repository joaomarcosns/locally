import AppLogoIcon from '@/components/app-logo-icon';

export default function AppLogo() {
    return (
        <>
            <div className="flex aspect-square size-8 items-center justify-center">
                <AppLogoIcon className="size-6 text-brand" />
            </div>
            <span className="ml-0.5 truncate text-[17px] font-medium tracking-[-0.01em]">
                locally
            </span>
        </>
    );
}
