import apiClient from './api'

export type CdnDomainList = {
  domains: App.Data.CdnDomainData[]
  // The public addresses every domain should resolve to, for DNS kept by hand.
  addresses: string[]
  cloudflareConfigured: boolean
  // Whether the domains need certificates: a plain-HTTP installation's do not.
  tls: boolean
}

class CdnDomainService {
  private readonly BASE_PATH = '/cdn-domains'

  constructor(private api = apiClient) {}

  async list(): Promise<CdnDomainList> {
    const res = await this.api.get(this.BASE_PATH)
    return { domains: res.data.data, ...res.data.meta }
  }

  async create(payload: App.Data.CdnDomain.StoreCdnDomainData): Promise<App.Data.CdnDomainData> {
    const res = await this.api.post(this.BASE_PATH, payload)
    return res.data.data
  }

  async update(
    id: number,
    payload: App.Data.CdnDomain.UpdateCdnDomainData,
  ): Promise<App.Data.CdnDomainData> {
    const res = await this.api.patch(`${this.BASE_PATH}/${id}`, payload)
    return res.data.data
  }

  async delete(id: number): Promise<void> {
    await this.api.delete(`${this.BASE_PATH}/${id}`)
  }

  /** Queues an issuance now; the certificate lands in the background. */
  async requestCertificate(id: number): Promise<void> {
    await this.api.post(`${this.BASE_PATH}/${id}/certificate`)
  }
}

export default new CdnDomainService()
