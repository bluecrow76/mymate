import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { DeviceStatus, DeviceType } from '../../../types';

// The Topologies page: recorded parents and links checked against MAC tables and LLDP reports.
// Read-only; the checks run on what discovery already collected.

export type CheckResult = 'top' | 'verified' | 'wrong' | 'incomplete' | 'unverified';
/** What's wrong or missing: the parent, the link, a port, a virtual machine's host, or all of it. */
export type Problem = 'parent' | 'link' | 'port' | 'host' | 'unrecorded';

export interface DeviceRef {
    id: number;
    name: string;
    device_type: DeviceType;
}

export interface CheckedDevice {
    id: number;
    name: string;
    device_type: DeviceType;
    status: DeviceStatus;
    paused: boolean;
    mgmt_ip: string | null;
    result: CheckResult;
    problems: Problem[];
    /** Why it can't be verified, in words. */
    reason: string | null;
    recorded: {
        parent: DeviceRef | null;
        links: { id: number; device: DeviceRef | null; far_port: string | null; own_port: string | null }[];
    };
    /** Where the network shows it. `sure` is false when it only fits what's recorded. */
    found: { device: DeviceRef; port: string | null; own_port: string | null; sure: boolean; reads: number } | null;
    virtual: boolean;
    evidence: { title: string; detail: string | null; at: string | null }[];
    tree_parent_id: number | null;
}

export type Counts = Record<CheckResult, number>;

export interface TopologyCheck {
    name: string;
    devices: CheckedDevice[];
    /** What keeps the check from being complete. */
    limits: { device: DeviceRef | null; title: string; detail: string }[];
    counts: Counts;
    read_from: string | null;
    read_to: string | null;
}

export interface TopologyRow {
    id: number;
    name: string;
    device_count: number;
    counts: Counts;
    read_at: string | null;
}

export type Scope = { kind: 'site' | 'map' | 'device'; id: number };

export function useTopologies(by: 'sites' | 'maps', enabled = true) {
    return useQuery({
        queryKey: ['topologies', 'list', by],
        enabled,
        placeholderData: keepPreviousData,
        queryFn: async (): Promise<TopologyRow[]> => (await apiClient.get<{ data: TopologyRow[] }>('/topologies', { params: { by } })).data.data,
    });
}

export function useTopologyCheck(scope: Scope) {
    return useQuery({
        queryKey: ['topologies', 'check', scope.kind, scope.id],
        queryFn: async (): Promise<TopologyCheck> => (await apiClient.get<{ data: TopologyCheck }>('/topologies/check', { params: { [scope.kind]: scope.id } })).data.data,
    });
}
