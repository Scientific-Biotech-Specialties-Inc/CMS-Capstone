export interface OcrExtractedData {
  business_partner: string;
  category: string;
  item_code: string;
  description: string;
  serial_number: string;
  sbu_number: string;
  region: 'Luzon' | 'Visayas' | 'Mindanao' | 'Unknown' | '';
  start_date: string;
  end_date: string;
  contract_value?: number | null;
  confidence_score: number;
}
