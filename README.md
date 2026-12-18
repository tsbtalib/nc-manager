# 🚀 NC Manager

A small local web app for managing and deploying websites on **Namecheap shared hosting** (or any cPanel host with FTP / SFTP).

I host a bunch of sites on Namecheap, and I got tired of cPanel's File Manager and dragging folders around in FileZilla. So I built a file manager that runs on my own machine in XAMPP. It also has a deploy command I can run from the terminal (or let an AI agent run 🤖).

---

## ✨ Features

**🗂️ File manager (browser)**
- Browse, upload, download, rename, move, copy and delete
- Edit files right in the browser ✏️
- `chmod` permissions
- Zip / unzip **on the server**, so uploading 1 zip beats uploading 3,000 tiny files
- Works over **FTP** and **SFTP**, and shows hidden files like `.htaccess` when you want them

**📦 Deploy CLI**
```bash
php app/deploy/deploy.php --doctor           # check everything is set up
php app/deploy/deploy.php --project=mysite   # dry run: shows what would change
php app/deploy/deploy.php --project=mysite --apply
```
- 4 methods: `sftp`, `zip`, `rsync`, `git` (or `auto` to pick the best)
- Dry run is the **default**. Nothing is touched until you add `--apply`
- It **never deletes** extra files on the server
- Deploy a specific git commit with `--ref=<commit>`

---

## 🏁 Getting started

⬇️ **Download** `nc-manager-v1.0.zip` from **[Releases](https://github.com/tsbtalib/nc-manager/releases/latest)**, or just clone the repo.

1. Install [XAMPP](https://www.apachefriends.org/) (or any PHP 8 + Apache) 🐘
2. Unzip it and drop the `nc-manager` folder into `htdocs/`
3. Open `http://localhost/nc-manager/`
4. Fill in your hosting details once. They're saved to `app/config.php`, which is git-ignored 🔒
5. For the CLI, copy `app/deploy/projects.example.json` to `projects.json` and add your sites

💡 On Namecheap, SFTP uses port **21098**, not 22.

---

## ⚠️ Important

> **Keep it local.** The manager has no login screen. Anyone who can open it can reach your hosting. Never upload it to a public server. The included `.htaccess` blocks direct access to `config.php`, but that's a seatbelt, not a lock 🔐

---

## 🧱 Built with

- Plain PHP + vanilla JS, no framework, no build step
- [phpseclib](https://github.com/phpseclib/phpseclib) (MIT) for SFTP / SSH 🙏

## 📄 License

MIT. See [LICENSE](LICENSE). Not affiliated with Namecheap.
