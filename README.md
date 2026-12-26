# LeanKanban · 精益看板

[![Kanboard](https://img.shields.io/badge/Kanboard-%E2%89%A51.2.60-244b5a)](https://kanboard.org/)
[![PHP](https://img.shields.io/badge/PHP-8.1%2B-777bb4)](https://www.php.net/)
[![Version](https://img.shields.io/badge/version-1.2.8-2f855a)](CHANGELOG.md)
[![License](https://img.shields.io/github/license/fen-fen/LeanKanban)](LICENSE)

**LeanKanban 是一个面向 Kanboard 的精益看板插件。** 它把「大任务 → 父卡片 → 子卡片」的三层工作结构放进一张二维矩阵：**泳道表示大任务，列表示工作阶段，卡片是真正的 Kanboard 任务**。父子卡片用 Kanboard 原生内部关联保存，父卡和子卡可以在同一泳道内各自跨列推进，不需要复制或维护另一套任务数据。

![LeanKanban 精益看板全页概览](docs/screenshots/01-lean-board-overview.png)

## 功能一览

- **矩阵视图**：左侧是大任务，顶部是项目已有阶段列；每个交叉格子里显示父卡片及嵌套的子卡片。
- **原生任务与父子关系**：父卡和子卡都是普通 Kanboard 任务，父子关系写入原生内部关联（`is a parent of` / `is a child of`）。原生任务详情、评论、附件、负责人、截止日期、标签和子任务能力不变。
- **父子独立流转**：父卡和子卡都可以在同一大任务内左右跨列移动，互不联动。父子同列时嵌套显示；父子异列时，子卡上方显示与父卡等宽的父名条。跨泳道拖动会被客户端和服务端拒绝。
- **大任务拖拽排序**：每条大任务左栏顶部有拖拽把手和上移 / 下移按钮，可以上下拖动整条大任务调整顺序；落点线实时显示目标位次，松手后顺序写入原生 `swimlanes.position`（刷新后保持）。拖拽中显示跟随浮层，支持自动滚动与 Escape 取消，上下移按钮同时作为键盘/无障碍替代入口。
- **卡片标签**：新建父卡片、子卡片和编辑卡片弹层使用**下拉复选**选择项目已有标签（点击展开复选列表，可连续勾选多个；只可选择已有标签，不在此处新建）；看板卡片展示标签 chip。如需新标签，请先在任务详情页的原生标签字段中添加。
- **页面编辑卡片**：每张父 / 子卡片动作条有「编辑」按钮，弹层可直接修改标题、描述、颜色、标签、开始 / 结束时间与 MetaMagik 自定义字段；不改变所在列、泳道、位置、父子关系、进度和评论。
- **卡片时间**：新增父卡片、子卡片和编辑卡片弹层都有可选的「开始时间」「结束时间」日期时间选择器（写入原生 `date_started` / `date_due`，可留空清除，结束不能早于开始）；卡片上显示「开始 …」与醒目的「截止 …」时间 chip，保留逾期提示。
- **MetaMagik 自定义字段**：自动读取 MetaMagik 的全局与当前项目自定义字段（text / textarea / number / date / list / radio / check / users / table / columneqcriteria），在三个卡片弹层中按类型编辑并校验必填，保存到 MetaMagik 同一份 `task_has_metadata`；卡片展示所有有值字段。未安装 MetaMagik 时自动不显示、不报错。
- **卡片进度**：父卡和子卡都能直接设置 0–100 的进度。进度只由用户操作：拖动到完成列以外的其它列不会改变进度（不再按列位置推算默认值）；拖入完成列会自动写入 100；从完成列拖出仍保持 100，不会回落或重算；手动保存的进度在移动中保留（移入完成列时按规则变为 100）。未设置过进度时，完成列显示 100，其余列显示 0。
- **原生评论**：直接在看板弹层中为父卡或子卡写评论，评论写入 Kanboard 原生评论区并显示数量。
- **完成归档与恢复**：大任务全部完成后可归档，归档页按「父卡片 → 子卡片」展示交付成果；支持逐条或全部收起、恢复回看板，收起状态按项目保存在浏览器中。
- **父 / 子卡片归档**：位于完成列的父卡片或子卡片可单独归档移出看板（含确认框）；归档页「已归档卡片」区按大任务集中列出，可逐张恢复回原列原位置。归档父卡不连带归档活动子卡，子卡继续显示「已归档」父名条。归档时间/操作者写入 Schema v3 新表 `lean_kanban_card_archives`。
- **管理员级联删除**：只有 Kanboard **应用管理员**可以删除大任务；删除会在一个事务中级联清理该大任务下的全部父/子卡片（包括已关闭卡片）及关联数据。项目成员、项目经理和观察员没有入口，直接调用接口也会返回 403。
- **任务详情与统计分析**：父卡详情会列出关联子卡，子卡详情会显示所属父卡；父卡统计分析同时给出包含子卡的时间口径、每列用时对比与子卡时间明细。
- **双语、主题与响应式**：界面与服务端/前端消息支持简体中文和英文，跟随当前用户语言；适配明暗主题，窄屏在矩阵内部横向滚动并固定左侧大任务栏。
- **安全默认值**：写操作要求 POST、AJAX 请求头、可复用 CSRF Token 和相应项目权限；输出转义，并校验任务、列、泳道和项目的归属。

完整版本变化见 [CHANGELOG.md](CHANGELOG.md)。

## 编写说明

LeanKanban 的插件代码与仓库文档使用 **DeepSeek** 编写。

## 演示

> 以下截图来自 v1.2.x 的示例项目环境，**演示数据不包含在仓库中**。

### 同一大任务内：同列嵌套与异列父名条

父子在同一列时子卡嵌套在父卡下并保持 86% 宽度右对齐；父子分处不同列时，子卡上方出现父名条，父卡仍留在自己的阶段列中。

![同列嵌套与异列父名条](docs/screenshots/02-lane-same-and-foreign-columns.png)

### 独立拖拽

拖动时显示浮卡、原位置占位、目标列高亮及移动提示；松手后通过接口局部刷新看板。

![拖拽父卡片时的浮卡与目标列高亮](docs/screenshots/03-drag-parent-independent.png)

### 完成归档

![归档页：全部完成的大任务按父子分组展示](docs/screenshots/10-archive-page.png)

归档大任务可以逐条收起或全部收起，收起状态在刷新后保留。

![归档页收起状态](docs/screenshots/13-archive-collapsed.png)

### 卡片归档

完成列中的父卡片 / 子卡片顶行有「归档」按钮：确认后卡片从看板移出（列、位置、父子关系、进度、评论不变），归档页底部「已归档卡片」区按大任务分组列出并可逐张「恢复卡片」。完整规则见下方「归档规则与数据说明」。

### 父卡详情与含子卡统计

| 父任务详情的关联子卡 | 父任务统计分析（含子卡口径） |
|---|---|
| ![父卡详情中的关联子卡片](docs/screenshots/08-parent-task-subtasks.png) | ![父卡的含子卡时间统计](docs/screenshots/09-parent-analytics-child-time.png) |

### 直接修改进度与评论

| 修改进度 | 添加评论 |
|---|---|
| ![修改卡片进度弹层](docs/screenshots/11-progress-dialog.png) | ![添加评论弹层](docs/screenshots/12-comment-dialog.png) |

### 管理员级联删除确认

删除确认框会列出该大任务下的全部卡片数（含已关闭卡片），并说明卡片、父子关系、进度与评论将一并永久删除。

![管理员删除大任务确认框](docs/screenshots/14-admin-delete-dialog.png)

### 深色主题与窄屏

| 深色主题 | 窄屏下固定大任务栏与表头 |
|---|---|
| ![深色主题下的精益看板](docs/screenshots/06-dark-theme.png) | ![窄屏横向滚动时的大任务栏固定效果](docs/screenshots/07-narrow-sticky.png) |

## 环境要求

| 项目 | 要求 |
|---|---|
| Kanboard | **1.2.60 或更高版本**（按 1.2.60 实现并验证） |
| PHP | 8.1+；实际验证环境为 PHP 8.3.6，源码另通过 PHP 8.0.30 的 `php -l` 语法检查 |
| 数据库 | 已验证 SQLite 3.45.1；MySQL、PostgreSQL 的建表与迁移逻辑已实现，但未做真实数据库验证 |
| 浏览器 | 新版 Chrome / Edge；依赖原生 `<dialog>`、Pointer Events 和 CSS `color-mix()` |
| 构建依赖 | 无。无需 Composer、npm 或前端构建，插件不依赖第三方前端库 |

## 安装

插件目录名、PHP namespace 和插件名都必须是 **`LeanKanban`**（区分大小写），并且 `plugins/LeanKanban/Plugin.php` 必须存在。

### 方式一：Git 克隆（推荐）

```bash
cd /path/to/kanboard/plugins
git clone https://github.com/fen-fen/LeanKanban.git LeanKanban
```

也可以使用 SSH：

```bash
git clone git@github.com:fen-fen/LeanKanban.git LeanKanban
```

确保 Web 服务器用户可以读取该目录。例如在 Linux 上可按实际运行用户调整属主：

```bash
sudo chown -R www-data:www-data /path/to/kanboard/plugins/LeanKanban
```

### 方式二：下载源码压缩包

在 GitHub 页面选择 **Code → Download ZIP**，解压后把目录重命名为 `LeanKanban`，再放到 Kanboard 的 `plugins/LeanKanban/` 下。

> GitHub 自动生成的源码包目录名通常带 `-main` 后缀，直接放入 `plugins/` 会因命名空间不匹配而无法加载，请先重命名。

安装完成后登录 Kanboard，打开任意项目，项目页签中会出现 **精益看板**。首次访问时，Kanboard 会根据当前数据库类型自动执行插件 Schema 迁移。

升级已有安装：

```bash
cd /path/to/kanboard/plugins/LeanKanban
git pull --ff-only
```

升级后重新加载页面即可；已有的任务、父子关系、进度和归档记录会保留，数据库迁移会自动执行。

## 首次使用

1. 打开一个项目，点击项目页签中的 **精益看板**。
2. 在工具条点击 **＋ 新建大任务**，填写名称和描述；也可以直接使用项目已有的泳道作为大任务。
3. 在某个大任务的阶段列中点击 **＋ 添加父卡片**，或点击左栏的 **新建父卡片**。
4. 在父卡片上点击 **＋ 子卡片**；随后可独立把父卡或子卡拖到同一大任务内的其他阶段列，也可以使用卡片上的左右箭头按钮。
5. 需要记录或沟通时，直接点击卡片上的进度条或评论图标；需要查看完整任务时点击卡片标题或 **详情**。

对于已有项目，**现有泳道会直接作为大任务，现有任务会作为父卡片显示**，不会复制或移动原任务。无需额外的导入步骤。

### 常用操作

| 操作 | 入口与说明 |
|---|---|
| 新建 / 编辑大任务 | 工具条「＋ 新建大任务」、左侧栏的编辑按钮 |
| 新建父卡片 | 列底部「＋ 添加父卡片」或左栏「新建父卡片」 |
| 新建子卡片 | 父卡动作条「＋ 子卡片」；子卡先与父卡同列，之后可独立移动 |
| 调整大任务顺序 | 拖动大任务左栏顶部的把手或标题区上下移动，或使用旁边的 ↑ / ↓ 按钮；顺序保存在原生 `swimlanes.position` |
| 选择标签 | 新建父 / 子卡片或编辑卡片弹层内点开「选择标签…」下拉，复选项目已有标签；如需新标签请先在任务详情页添加 |
| 编辑卡片内容 | 每张卡片动作条「编辑」：改标题、描述、颜色与标签，保存后看板局部刷新 |
| 移动卡片 | 拖动卡片，或使用卡片底部的左右箭头按钮 |
| 解除父子关系 | 子卡「解除」；任务保留在原列，并成为顶层父卡片 |
| 改进度 / 加评论 | 每张卡片上的进度条和评论按钮，提交后局部刷新看板 |
| 完成归档 | 大任务满足条件后，左侧栏「完成归档」 |
| 归档完成卡片 | 看板完成列的父 / 子卡片顶行「归档」按钮；归档页「已归档卡片」区可逐张「恢复卡片」 |
| 查看 / 恢复归档 | 工具条「归档查看」；归档页支持逐条或全部收起、恢复 |
| 删除大任务 | 仅应用管理员：看板或归档页的红色删除按钮，需二次确认 |

### 权限

| 能力 | 项目观察员（只读） | 项目成员 / 项目经理 | 应用管理员 |
|---|:---:|:---:|:---:|
| 查看看板与归档页 | ✓ | ✓ | ✓ |
| 新建、编辑、移动卡片，改进度、评论、归档、恢复 | — | ✓ | ✓ |
| 删除大任务及其全部卡片 | — | — | ✓ |

这里的「应用管理员」指 Kanboard 全局管理员（`userSession->isAdmin()`），**不是项目经理**。只读用户页面不渲染写操作入口，直接请求写接口同样会按角色拒绝。

> **删除大任务不可恢复。** 它会永久删除该大任务下的所有父卡片和子卡片（包括已关闭卡片），并一并清理原生内部关联、评论、原生子任务、附件/文件、标签/元数据以及插件的进度和归档记录。它不会进入归档页。确认框会显示将受影响的卡片数量。

## 归档规则与数据说明

- **归档条件**：大任务至少有一张卡片，并且所有未关闭卡片都位于末尾阶段列（位置值最高的列，可以有多列）；已关闭卡片按完成计算。未满足条件时按钮禁用，`archiveLane` 接口返回 409。空大任务不能归档，请直接删除。
- **归档含义**：把原生泳道设为非活动（`swimlanes.is_active = 0`）并写入归档时间、操作者等插件元数据。**不会删除任务**。恢复后大任务回到看板末尾，卡片所在列、父子关系、评论和进度保持不变。
- **卡片归档（v1.2.4）**：完成列（`position` 最大的列）中的 active 父/子卡片可单独归档：原生关闭任务（`tasks.is_active = 0`，`date_completed` 记时）+ `lean_kanban_card_archives` 元数据；未完成/已归档/大任务已归档返回 409，非成员或坏 CSRF 403。归档父卡不会归档仍活动的子卡（它们继续显示「已归档」父名条）。归档页「已归档卡片」区只列活动大任务的 `is_active=0` 卡片；恢复 `is_active=1` 回到原列原位置；已归档大任务内的卡片须先恢复大任务。看板统计仍只算 active 卡片，lane 统计另显示「已归档 N」。
- **原生内部关联**：父 → 子和子 → 父各一条 `task_has_links` 记录，通过 Kanboard 的 `TaskLinkModel` 创建和移除。一个大任务内最多三层：泳道 → 父卡片 → 子卡片。
- **统计分析**：父卡的工作时间和周期时间按「父卡 + 全部子卡」的最早开始/创建到最晚完成（未完成按当前时间）计算合并跨度；每列用时按各任务分别统计后求和。结果中同时给出仅父卡和子卡合计，避免把并行时间误读为串行相加。
- **插件表**：`lean_kanban_task_progress` 保存卡片由用户设置的进度（手动保存，或移入完成列时写入 100），`lean_kanban_lane_archives` 保存大任务归档元数据，`lean_kanban_card_archives`（Schema v3）保存卡片归档元数据；从旧版本升级时，原 `lean_kanban_links` 会迁移为原生内部关联，旧表仅保留作为备份，不再作为父子关系的权威来源。
- **不改核心**：插件不修改 Kanboard 核心文件、核心表结构或其他插件的数据。任务详情页的子任务、内部关联和统计分析通过模板 override 扩展，因此升级 Kanboard 后建议回归检查这三处页面。

## 卸载与数据保留

- **普通卸载**（Kanboard 插件页停用/删除，或移除 `plugins/LeanKanban/`）只会移除插件文件，**不会删除**任务、原生父子关联、进度/归档表或插件 Schema 记录。重新安装后可继续使用原有数据。
- **彻底清理**前请先停用插件并备份数据库，再手动清理 `lean_kanban_task_progress`、`lean_kanban_lane_archives`、旧备份表 `lean_kanban_links` 以及 `plugin_schema_versions` 中该插件的版本记录。
- 任务、原生内部关联和归档泳道（`swimlanes.is_active = 0`）属于 Kanboard 数据，普通卸载时不会自动删除；如需同时恢复或移除相关原生关联，请先确认没有其他业务在使用，再按 Kanboard 的运维流程处理。

## 已知边界

- 只支持「大任务（泳道）→ 父卡片 → 子卡片」三层，不支持给子卡再挂子卡。
- 卡片拖拽只支持**同一大任务内左右跨列**；跨泳道会被客户端和服务端拒绝。移动卡片不会带动它的子卡或父卡。大任务（泳道）本身支持上下拖拽排序（`moveLane`），只调整 active 泳道的 `swimlanes.position`，不动卡片数据。
- 父子关系以 Kanboard 原生内部关联为准；请不要在数据库或原生内部关联界面手工改挂这些父子链接，否则可能与看板的分组规则不一致。
- 归档不会自动发生，必须手动点击「完成归档」；未全部完成的大任务不能归档。
- 看板始终显示活动泳道和任务，不解析 Kanboard 的搜索过滤语法；原生看板仍会显示全部任务（包括子卡）。
- 不提供把已有普通任务直接「转挂」为子卡的界面；子卡需通过父卡的「＋ 子卡片」新建，解除关系后可独立存在。
- MySQL 和 PostgreSQL 的 Schema 已实现但未实机验证；目前完整验证口径是 Kanboard 1.2.60 + PHP 8.3.6 + SQLite。
- 详情页和统计页依赖 Kanboard 1.2.60 的核心模板路径，升级 Kanboard 或主题后需复核兼容性。

## 目录结构

```text
.
├── Plugin.php                  # 插件注册、ACL、资源与模板扩展入口
├── Controller/                 # 看板、归档与全部写接口
├── Model/                      # 数据读取、关系、进度、归档、级联删除
├── Helper/                     # 父卡详情与含子卡统计
├── Schema/                     # SQLite / MySQL / PostgreSQL 建表与迁移
├── Template/                   # 看板、归档、任务详情模板
├── Locale/                     # zh_CN / en_US 翻译目录
├── Assets/                     # 原生 CSS 与 JavaScript
├── docs/screenshots/           # README 演示截图
├── CHANGELOG.md
├── LICENSE
└── README.md
```

## 开发与校验

本插件不需要打包步骤。提交前至少执行 PHP 语法检查和 JavaScript 语法检查：

```bash
find . -path './.git' -prune -o -name '*.php' -print0 | xargs -0 -n1 php -l
node --check Assets/js/lean-kanban.js
```

Windows PowerShell：

```powershell
Get-ChildItem -Recurse -Filter *.php | ForEach-Object { php -l $_.FullName }
node --check Assets/js/lean-kanban.js
```

之后请在 Kanboard 1.2.60 环境中回归看板拖拽、归档/恢复、任务详情与管理员删除等关键路径。版本号在 `Plugin.php` 的 `getPluginVersion()` 中维护，变化记录在 [CHANGELOG.md](CHANGELOG.md)。

## 反馈

- 问题与建议：[GitHub Issues](https://github.com/fen-fen/LeanKanban/issues)
- 仓库地址：[github.com/fen-fen/LeanKanban](https://github.com/fen-fen/LeanKanban)

## 许可证

[MIT](LICENSE) © 2026 fen-fen。Kanboard 是 Frédéric Guillot 及贡献者的 MIT 开源项目；LeanKanban 是独立插件，不修改 Kanboard 核心文件。
