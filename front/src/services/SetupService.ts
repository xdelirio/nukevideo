import apiClient from './api'

class SetupService {
  private readonly BASE_PATH = '/setup-checklist'

  constructor(private api = apiClient) {}

  /** What the installation still needs before it can take an upload and play it back. */
  async steps(): Promise<App.Data.SetupStepData[]> {
    const res = await this.api.get(this.BASE_PATH)
    return res.data.data
  }

  /** Ask the bucket now: that it answers, takes a write, and lets the panel upload (CORS). */
  async checkStorage(): Promise<App.Data.ValidationCheckData[]> {
    const res = await this.api.post(`${this.BASE_PATH}/storage-check`)
    return res.data.data
  }
}

export default new SetupService()
