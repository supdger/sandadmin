export const LVXU_AGENT_KEY = 'lvxu.case_assistant';
export const LVXU_STATUTE_SCOPE = 'lvxu:statute';
export const LVXU_CASE_SCOPE = 'lvxu:case';

export type LvxuKnowledgeScope = typeof LVXU_STATUTE_SCOPE | typeof LVXU_CASE_SCOPE;

export const LVXU_KNOWLEDGE_SCOPES: LvxuKnowledgeScope[] = [LVXU_STATUTE_SCOPE, LVXU_CASE_SCOPE];

export const LVXU_CASE_STAGES = ['intake', 'filing', 'trial', 'judgment', 'enforcement', 'closed'] as const;
export type LvxuCaseStage = (typeof LVXU_CASE_STAGES)[number];
