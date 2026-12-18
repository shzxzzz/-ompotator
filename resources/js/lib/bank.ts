export const questionChannel = "comolator:questions";
export const types = {
  single: "Один вариант",
  multiple: "Несколько вариантов",
  boolean: "Верно / неверно",
  text: "Короткий текст",
  numeric: "Численный ответ",
};
export type Topic = { id: number; name: string };
export type BankItem = {
  id: number;
  topic_id: number;
  text: string;
  type: keyof typeof types;
  options_json: string[] | null;
};
