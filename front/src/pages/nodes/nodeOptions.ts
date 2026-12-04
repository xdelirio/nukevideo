export type NodeType = 'worker' | 'proxy'
export type NodeAccel = 'none' | 'intel' | 'nvidia'

export const nodeTypeOptions: { value: NodeType; label: string }[] = [
  { value: 'worker', label: 'Worker' },
  { value: 'proxy', label: 'Proxy' },
]

export const nodeAccelOptions: { value: NodeAccel; label: string }[] = [
  { value: 'none', label: 'None (CPU only)' },
  { value: 'intel', label: 'Intel (Quick Sync)' },
  { value: 'nvidia', label: 'NVIDIA (NVENC)' },
]
