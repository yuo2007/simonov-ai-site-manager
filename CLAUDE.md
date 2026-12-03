# simonov-ai-site-manager — правила роботи

---

## Звітуй в Orchestration

Цей проект — частина портфеля, яким керує `D:\Selfprojects\Orchestration` (LLM-wiki + задачі).
Сторінка проекту: `wiki/projects/simonov-ai-site-manager.md`, задачі: `tasks/inbox.md` (секція проекту).

Наприкінці сесії, якщо змінилось щось суттєве (реліз, нова функція, рішення, проблема, дохід чи витрати):
1. Онови frontmatter і текст `wiki/projects/simonov-ai-site-manager.md` (статус, `next_lever`, `updated`), закрий або додай задачі.
2. Допиши рядок у `wiki/log.md`: `## YYYY-MM-DD — simonov-ai-site-manager: що змінено`.
3. Закоміть і запуш Orchestration (`git push origin` — іде одразу у Forgejo і GitHub), а цей репозиторій — `git push origin` (у плагіна: `git push forgejo` і, для релізів, `origin`).

Правила Orchestration (контексти, секрети, рівні автономії) — у його `CLAUDE.md`.
