/* Native disposable Apache fixture only. Never linked into or shipped with
 * the product. Freeze the exact worker just before/after one real unlink,
 * so the test can kill it at a deterministic filesystem boundary without
 * editing any PHP source, ledger, or lifecycle implementation. */
#define _GNU_SOURCE
#include <dlfcn.h>
#include <errno.h>
#include <fcntl.h>
#include <limits.h>
#include <signal.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>
#include <unistd.h>

static void cut(const char *path, const char *phase) {
    const char *control=getenv("SCM_QA_CUT_CONTROL"), *witness=getenv("SCM_QA_CUT_WITNESS");
    if (!control || !witness || !path || path[0]!='/') return;
    int fd=open(control,O_RDONLY|O_NOFOLLOW|O_CLOEXEC);
    if(fd<0) return;
    char rule[PATH_MAX+32]; ssize_t n=read(fd,rule,sizeof(rule)-1);close(fd);
    if(n<=0) return;
    rule[n]='\0';char *sep=strchr(rule,'\n');if(!sep)return;*sep++='\0';
    if(strcmp(rule,phase)!=0 || strcmp(sep,path)!=0)return;
    fd=open(witness,O_WRONLY|O_CREAT|O_EXCL|O_NOFOLLOW|O_CLOEXEC,0600);if(fd<0)return;
    char out[64];int len=snprintf(out,sizeof(out),"%ld\n",(long)getpid());
    if(len>0 && write(fd,out,(size_t)len)==len){close(fd);raise(SIGSTOP);return;}
    close(fd);
}
int unlink(const char *path) {
    static int (*real_unlink)(const char *)=NULL;
    if(!real_unlink)real_unlink=dlsym(RTLD_NEXT,"unlink");
    cut(path,"before"); int rc=real_unlink(path); int saved=errno;
    if(rc==0)cut(path,"after");
    errno=saved;return rc;
}
int unlinkat(int dirfd,const char *path,int flags) {
    static int (*real_unlinkat)(int,const char *,int)=NULL;
    if(!real_unlinkat)real_unlinkat=dlsym(RTLD_NEXT,"unlinkat");
    cut(path,"before");int rc=real_unlinkat(dirfd,path,flags);int saved=errno;
    if(rc==0)cut(path,"after");
    errno=saved;return rc;
}
