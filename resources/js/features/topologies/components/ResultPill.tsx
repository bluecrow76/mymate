import { Check, Minus, TreeStructure, WarningCircle, X, type Icon } from '@phosphor-icons/react';
import type { CheckedDevice, CheckResult, Counts } from '../api/topologies';
import { resultLabel } from '../lib/tree';

const LOOK: Record<CheckResult, { icon: Icon; tint: string }> = {
    top: { icon: TreeStructure, tint: 'bg-white/[0.06] text-white/70' },
    verified: { icon: Check, tint: 'bg-emerald-500/15 text-emerald-300' },
    wrong: { icon: X, tint: 'bg-rose-500/15 text-rose-300' },
    incomplete: { icon: WarningCircle, tint: 'bg-amber-500/15 text-amber-300' },
    unverified: { icon: Minus, tint: 'bg-white/[0.06] text-white/70' },
};

function Pill({ result, children }: { result: CheckResult; children: React.ReactNode }) {
    const { icon: Icon, tint } = LOOK[result];
    return (
        <span className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-full py-0.5 pl-2 pr-2.5 text-xs font-semibold ${tint}`}>
            <Icon weight="bold" className="h-3 w-3" aria-hidden="true" />
            {children}
        </span>
    );
}

export function ResultPill({ device }: { device: Pick<CheckedDevice, 'result' | 'problems'> }) {
    return <Pill result={device.result}>{resultLabel(device)}</Pill>;
}

export function CountPills({ counts }: { counts: Counts }) {
    return (
        <div className="flex flex-wrap gap-2">
            <Pill result="verified">{counts.verified} verified</Pill>
            <Pill result="wrong">{counts.wrong} wrong</Pill>
            <Pill result="incomplete">{counts.incomplete} incomplete</Pill>
            <Pill result="unverified">{counts.unverified} can't verify</Pill>
        </div>
    );
}
