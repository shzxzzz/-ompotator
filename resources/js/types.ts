export interface Teacher {
  id: number;
  name: string;
  email: string;
}
export interface SharedProps {
  auth: { user: Teacher | null };
  flash: { status?: string };
  [key: string]: unknown;
}
export type Section = "classrooms" | "groups" | "questions" | "tests" | "archive";
