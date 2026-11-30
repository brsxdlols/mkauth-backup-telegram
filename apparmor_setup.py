"""Prepara as ferramentas e a interface do AppArmor sem desativar a proteção."""
import os
import pathlib
import re
import shutil
import subprocess


def locate(name):
    paths = [shutil.which(name)] + [directory + '/' + name for directory in ['/usr/bin', '/usr/sbin', '/sbin', '/bin', '/usr/local/sbin', '/usr/local/bin']]
    for value in paths:
        if value and pathlib.Path(value).is_file() and os.access(value, os.X_OK):
            resolved = str(pathlib.Path(value).resolve())
            if re.match(r'^/[-./A-Za-z0-9_]+$', resolved):
                return resolved
    return None


def prepare_apparmor(prefix, target, put):
    tools = {name: locate(name) for name in ['aa-exec', 'apparmor_parser']}
    missing = [name for name, value in tools.items() if not value]
    if missing:
        if prefix != pathlib.Path('/'):
            raise RuntimeError('Ferramentas AppArmor ausentes: ' + ', '.join(missing))
        apt = locate('apt-get')
        if not apt:
            raise RuntimeError('Faltam ' + ', '.join(missing) + '. Instale o pacote apparmor pelo gerenciador da distribuicao.')
        print('Instalando ferramentas AppArmor pelo repositorio configurado do sistema...', flush=True)
        env = dict(os.environ)
        env['DEBIAN_FRONTEND'] = 'noninteractive'
        try:
            subprocess.run([apt, '-y', '--no-install-recommends', '-o', 'Dpkg::Options::=--force-confold', 'install', 'apparmor'], check=True, env=env)
        except subprocess.CalledProcessError:
            raise RuntimeError('Nao foi possivel instalar apparmor. Confira os erros do gerenciador de pacotes acima. Nenhuma verificacao de assinatura foi desativada.')
        tools = {name: locate(name) for name in ['aa-exec', 'apparmor_parser']}
        missing = [name for name, value in tools.items() if not value]
        if missing:
            raise RuntimeError('Ferramentas ainda ausentes apos instalar apparmor: ' + ', '.join(missing))
    interface = target('/sys/kernel/security/apparmor')
    if not interface.is_dir() and prefix == pathlib.Path('/'):
        mount = locate('mount')
        if not mount:
            raise RuntimeError('AppArmor precisa de securityfs, mas o comando mount nao esta disponivel.')
        point = '/sys/kernel/security'
        if os.path.ismount(point):
            raise RuntimeError('A interface AppArmor nao esta acessivel em securityfs. Verifique a configuracao do host/container; a protecao nao sera desativada.')
        print('Montando securityfs para carregar o perfil protegido do addon...', flush=True)
        try:
            subprocess.run([mount, '-t', 'securityfs', 'securityfs', point], check=True)
        except subprocess.CalledProcessError:
            raise RuntimeError('O host nao permitiu montar securityfs. E necessario habilitar o acesso administrativo ao AppArmor neste ambiente.')
        if not interface.is_dir():
            raise RuntimeError('securityfs foi montado, mas a interface AppArmor nao esta disponivel.')
        fstab = target('/etc/fstab')
        if fstab.is_file():
            original = fstab.read_text()
            entries = [line.split() for line in original.splitlines() if line.strip() and not line.lstrip().startswith('#')]
            if not any(len(fields) >= 3 and fields[1] == point for fields in entries):
                put('/etc/fstab', (original.rstrip() + '\n\n# AppArmor kernel interface\nsecurityfs /sys/kernel/security securityfs defaults,nofail 0 0\n').encode(), fstab.stat().st_mode & 0o777)
    return tools['aa-exec'], tools['apparmor_parser']
