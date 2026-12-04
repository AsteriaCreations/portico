@echo off
REM Daily entry point for Windows Task Scheduler.
REM See docs/DEPLOYMENT.md "Scheduled tasks" for how to register this as a scheduled task.

cd /d "%~dp0.."
php artisan events:archive-ended >> storage\logs\archive-ended.log 2>&1
