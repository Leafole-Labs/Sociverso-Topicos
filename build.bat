@echo off
REM Leafole Social - build entry point (Windows)
REM Logic is implemented in Python. This script only forwards arguments.
REM
REM Planned usage:
REM   build.bat topicos-k
REM   build.bat topicos-a
REM   build.bat all

where python >nul 2>nul
if %errorlevel%==0 (
    python build.py %*
    exit /b %errorlevel%
)

where py >nul 2>nul
if %errorlevel%==0 (
    py -3 build.py %*
    exit /b %errorlevel%
)

echo Error: Python 3 was not found. Install Python 3 to run the build.
exit /b 1
