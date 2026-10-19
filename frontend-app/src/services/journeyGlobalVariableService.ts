import axiosInstance from '../core/api/axiosInstance';
import type { JourneyVariableDataType } from '../types/journey';

export interface GlobalVariable {
  id?: number;
  name: string;
  data_type: JourneyVariableDataType;
  default_value: string | null;
}

/** Global journey variables (2026-10-18): one list per client, offered in every journey. */
const journeyGlobalVariableService = {
  list() {
    return axiosInstance.get<{ data: GlobalVariable[] }>('/whatsapp/global-variables').then((res) => res.data.data);
  },
  save(variables: GlobalVariable[]) {
    return axiosInstance
      .put<{ message: string; data: GlobalVariable[] }>('/whatsapp/global-variables', {
        variables: variables.map(({ name, data_type, default_value }) => ({ name, data_type, default_value })),
      })
      .then((res) => res.data.data);
  },
};

export default journeyGlobalVariableService;
