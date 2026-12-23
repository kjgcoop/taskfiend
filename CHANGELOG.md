# Changes Since the Last Release

## Save as Template Fixed

**Save as Template** now creates a template that shows up on the Templates page right away, and takes you there. Before, it saved in an old format that the page didn't list. If you leave the description blank, the template keeps the project's description. See Upgrade Steps to recover templates saved in the meantime.

## Project Attachments

Projects can now have files of their own, added from the project details panel. They accept the same file types and sizes as task attachments, and can be added or deleted by the owner and project members. They're carried along when a project is duplicated, saved as a template or exported as a template zip, and are included in your data export.

## Project Details Panel

"Details" in a project's three-dot menu now opens a wide side panel instead of a small popup. Saving leaves it open; press Escape or Close to get back to the task list; if you have unsaved changes, it asks first.

- The description is rendered as Markdown, with a much larger editor.
- Project members (not only the owner) can now open the panel and edit the description. Name, status, end date, people and background image are still the owner's to change. Someone who only has a task in the project can't see the panel.
- **Linked Tasks** lists tasks whose description or comments link to the project.
- **Also Assigned to Tasks** lists people who have tasks in the project without being assigned to it.
- If someone else saves the description while you're editing it, you're warned instead of overwriting their version.

So that people with only a single task in a project can't read its description another way, such a user can no longer duplicate the project (which also copied tasks they couldn't see), the API and data export leave it out for them, and the change log records that it changed without quoting it.

## Light Mode

The profile menu now has a **Switch to Light Mode** / **Switch to Dark Mode** option between "Profile" and "Log Out". Light mode gives pages a white background and black text; tag, status and other meaningful colors are unchanged. The choice is remembered in your browser only (not your account), and dark mode remains the default.

## Search Templates

The Search page's "Search in" options now include a **Templates** checkbox. It's unchecked by default; check it to include tasks that live in project templates. The search bar in the top navigation is unchanged and never searches templates.

## Project Backgrounds Fill Tall Screens

A project's background image now extends to the bottom of the window, even when the task list is short (for example, on a very large monitor).

## Multiple Attachments on Comments

A comment can now carry several files instead of just one: pick as many as you like with **Choose files**, on both the task page and the side panel. Existing comment attachments are carried over automatically when you run `php artisan migrate`.

## Typed #Project Tokens Win Over the Current Page's Project

Typing `#project` in the quick-add bar while on a project page (or any page that pre-fills a project) now files the task in the project you typed, instead of silently keeping the page's project.

A `#word` that isn't a project (a hashtag, say) now always stays in the task's name. Previously it was deleted whenever the quick-add bar was on a project page.

## Load More for Inactive Projects

The Inactive Projects section on the Projects page now shows the first 100 done and archived projects, with a **Load more** button that fetches another 100 each time it's clicked.

## Side Panel Keeps Unmatched @Tokens in Task Names

Editing a task's name in the side panel no longer deletes text like `@notatag` or `#nothing` that doesn't match a real tag or project. Only tokens picked from the autocomplete are removed, matching quick-add.

## Upgrade Steps

Run the new database migration, and rebuild the front-end assets (the new panel uses styles that an older build doesn't have):

```bash
php artisan migrate
```

```bash
npm run build
```

If you used **Save as Template** and the template never appeared, this adds it to the Templates page (it's safe to run more than once):

```bash
php artisan templates:convert-to-projects
```
