import apiClient from './api'

class ProjectService {
  private readonly BASE_PATH = '/projects'

  constructor(private api = apiClient) { }

  async index(): Promise<App.Data.ProjectData[]> {
    const res = await this.api.get(this.BASE_PATH)
    return res.data.data
  }

  async show(ulid: string): Promise<App.Data.ProjectData> {
    const res = await this.api.get(`${this.BASE_PATH}/${ulid}`)
    return res.data.data
  }

  async store(data: App.Data.Project.StoreProjectData): Promise<App.Data.ProjectData> {
    const res = await this.api.post(this.BASE_PATH, data)
    return res.data.data
  }

  async update(ulid: string, data: App.Data.Project.UpdateProjectData): Promise<App.Data.ProjectData> {
    const res = await this.api.put(`${this.BASE_PATH}/${ulid}`, data)
    return res.data.data
  }

  /** Revokes the current key and returns the project with the new plain-text key in `apiKey.token`. */
  async regenerateApiKey(ulid: string): Promise<App.Data.ProjectData> {
    const res = await this.api.post(`${this.BASE_PATH}/${ulid}/api-key`)
    return res.data.data
  }

  async destroy(ulid: string) {
    return this.api.delete(`${this.BASE_PATH}/${ulid}`)
  }
}

export default new ProjectService()
